<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\CorrectionRequest;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\CorrectionDecided;
use App\Services\DashboardService;
use App\Services\ReportService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2026-12-02 is a Wednesday. Default schedule 09:00-18:00, 10 min grace. */
class CorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Storage::fake(config('attendance.face.disk'));
        Notification::fake();
        Carbon::setTestNow('2026-12-02 19:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role = 'Employee'): User
    {
        return User::factory()->create()->assignRole($role);
    }

    private function request(User $user, array $data = [])
    {
        return $this->actingAs($user)->post('/corrections', $data + [
            'work_date' => '2026-12-02', 'check_in' => '08:50', 'reason' => 'Phone battery was dead this morning',
        ]);
    }

    // ---------- employee request ----------

    public function test_employee_submits_a_request_with_a_private_attachment(): void
    {
        $employee = $this->user();

        $this->request($employee, ['check_out' => '18:05', 'attachment' => UploadedFile::fake()->create('mc.pdf', 200, 'application/pdf')])
            ->assertRedirect('/corrections');

        $req = CorrectionRequest::firstOrFail();
        $this->assertSame(['check_in' => '08:50', 'check_out' => '18:05'], $req->requested_change);
        $this->assertSame('pending', $req->status);
        $this->assertStringStartsWith('corrections/', $req->attachment_path);
        Storage::disk(config('attendance.face.disk'))->assertExists($req->attachment_path);
        $this->assertTrue(AuditLog::where('action', 'correction.requested')->exists());
        $this->actingAs($employee)->get('/corrections')->assertOk()->assertSee('pending');
    }

    public function test_request_validation(): void
    {
        $employee = $this->user();

        $this->request($employee, ['work_date' => '2026-12-03'])->assertSessionHasErrors('work_date');          // future
        $this->request($employee, ['work_date' => '2026-10-01'])->assertSessionHasErrors('work_date');          // too old
        $this->request($employee, ['check_in' => null])->assertSessionHasErrors('check_in');                    // no time
        $this->request($employee, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->request($employee, ['attachment' => UploadedFile::fake()->create('x.exe', 10)])->assertSessionHasErrors('attachment');

        $this->request($employee)->assertSessionHasNoErrors();
        $this->request($employee)->assertSessionHasErrors('work_date'); // one pending request per date
        $this->assertSame(1, CorrectionRequest::count());
    }

    // ---------- HR decision ----------

    public function test_approval_adds_manual_records_keeps_the_original_and_notifies(): void
    {
        $employee = $this->user();
        // Existing day: late check-in at 09:40, no check-out.
        $day = AttendanceDay::create(['user_id' => $employee->id, 'work_date' => '2026-12-02', 'opened_at' => '2026-12-02 09:40:00',
            'status' => 'open', 'day_status' => 'late', 'expected_end_at' => '2026-12-02 18:00:00']);
        $original = AttendanceRecord::create(['user_id' => $employee->id, 'attendance_day_id' => $day->id, 'type' => 'in',
            'server_time' => '2026-12-02 09:40:00', 'status' => 'present_late']);
        $day->update(['check_in_record_id' => $original->id]);

        $this->request($employee, ['check_out' => '18:05']);
        $req = CorrectionRequest::firstOrFail();
        $hr = $this->user('HR Admin');

        $this->actingAs($hr)->post("/admin/corrections/{$req->id}/approve")->assertSessionHasErrors('decision_reason');
        $this->actingAs($hr)->post("/admin/corrections/{$req->id}/approve", ['decision_reason' => 'Badge reader log confirms 08:50'])->assertRedirect();

        $req->refresh();
        $this->assertSame('approved', $req->status);
        $this->assertSame($hr->id, $req->decided_by);

        $day->refresh();
        $this->assertSame('2026-12-02 08:50:00', $day->opened_at->toDateTimeString());
        $this->assertSame('2026-12-02 18:05:00', $day->closed_at->toDateTimeString());
        $this->assertSame('present', $day->day_status);
        $this->assertSame('closed', $day->status);
        $this->assertSame(555, $day->total_minutes);

        $this->assertNotNull($original->fresh()->superseded_at); // kept, not deleted
        $manual = AttendanceRecord::where('source', 'manual_correction')->get();
        $this->assertCount(2, $manual);
        $this->assertTrue($manual->every(fn ($r) => $r->correction_request_id === $req->id));
        $this->assertSame('present_on_time', $manual->firstWhere('type', 'in')->status);

        $log = AuditLog::where('action', 'attendance.corrected')->firstOrFail();
        $this->assertSame('2026-12-02 09:40:00', $log->old_values['check_in']);
        $this->assertSame('2026-12-02 08:50:00', $log->new_values['check_in']);
        $this->assertStringContainsString('Badge reader log confirms 08:50', $log->reason);
        $this->assertTrue(AuditLog::where('action', 'correction.approved')->exists());

        Notification::assertSentTo($employee, CorrectionDecided::class, fn ($n, $channels) => in_array('mail', $channels, true) && in_array('database', $channels, true));
        $this->actingAs($hr)->post("/admin/corrections/{$req->id}/reject", ['decision_reason' => 'again'])->assertSessionHasErrors('decision_reason');
    }

    public function test_rejection_changes_no_attendance_and_notifies(): void
    {
        $employee = $this->user();
        $this->request($employee);
        $req = CorrectionRequest::firstOrFail();

        $this->actingAs($this->user('HR Admin'))->post("/admin/corrections/{$req->id}/reject", ['decision_reason' => 'No evidence']);

        $this->assertSame('rejected', $req->fresh()->status);
        $this->assertSame(0, AttendanceRecord::count());
        Notification::assertSentTo($employee, CorrectionDecided::class);
        $this->assertTrue(AuditLog::where('action', 'correction.rejected')->where('reason', 'No evidence')->exists());
    }

    public function test_correction_permissions(): void
    {
        $employee = $this->user();
        $this->request($employee);
        $req = CorrectionRequest::firstOrFail();

        foreach (['Employee', 'Management'] as $role) {
            $this->actingAs($this->user($role))->get('/admin/corrections')->assertForbidden();
            $this->actingAs($this->user($role))->post("/admin/corrections/{$req->id}/approve", ['decision_reason' => 'x'])->assertForbidden();
        }
        $this->actingAs($this->user('HR Admin'))->get('/admin/corrections')->assertOk()->assertSee('Phone battery was dead');
        $this->assertSame('pending', $req->fresh()->status);
    }

    public function test_attachment_download_is_permission_checked_and_logged(): void
    {
        $this->request($this->user(), ['attachment' => UploadedFile::fake()->create('mc.pdf', 50, 'application/pdf')]);
        $req = CorrectionRequest::firstOrFail();

        $this->actingAs($this->user())->get("/admin/corrections/{$req->id}/attachment")->assertForbidden();
        $this->actingAs($this->user('HR Admin'))->get("/admin/corrections/{$req->id}/attachment")->assertOk();
        $this->assertTrue(AccessLog::where('resource_type', 'correction_attachment')->where('resource_id', $req->id)->exists());
    }

    // ---------- direct correction and day page ----------

    public function test_hr_direct_correction_needs_a_reason_and_shows_in_the_day_history(): void
    {
        $employee = $this->user();
        $day = AttendanceDay::create(['user_id' => $employee->id, 'work_date' => '2026-12-02', 'status' => 'no_scan', 'day_status' => 'absent']);
        $hr = $this->user('HR Admin');

        $this->actingAs($hr)->post("/admin/days/{$day->id}/correct", ['check_in' => '09:05'])->assertSessionHasErrors('reason');
        $this->actingAs($hr)->post("/admin/days/{$day->id}/correct", ['check_in' => '09:05', 'check_out' => '17:30', 'reason' => 'Worked at client site'])
            ->assertSessionHasNoErrors();

        $day->refresh();
        $this->assertSame('present', $day->day_status);
        $this->assertSame('early_departure', AttendanceRecord::where('type', 'out')->firstOrFail()->status);

        $this->actingAs($hr)->get("/admin/days/{$day->id}")
            ->assertOk()->assertSee('Worked at client site')->assertSee($hr->name)->assertSee('attendance.corrected')
            ->assertSee('manual_correction')->assertSee('"day_status":"absent"');
    }

    public function test_check_out_only_needs_an_existing_check_in_and_night_shift_wraps(): void
    {
        $employee = $this->user();
        $day = AttendanceDay::create(['user_id' => $employee->id, 'work_date' => '2026-12-02', 'status' => 'no_scan', 'day_status' => 'absent']);
        $hr = $this->user('HR Admin');

        $this->actingAs($hr)->post("/admin/days/{$day->id}/correct", ['check_out' => '18:00', 'reason' => 'x x'])->assertSessionHasErrors('check_out');

        $this->actingAs($hr)->post("/admin/days/{$day->id}/correct", ['check_in' => '22:00', 'check_out' => '06:00', 'reason' => 'Night duty']);
        $this->assertSame('2026-12-03 06:00:00', $day->fresh()->closed_at->toDateTimeString());
        $this->assertSame(480, $day->fresh()->total_minutes);
    }

    public function test_authorized_absence_counts_like_leave_and_appears_in_reports(): void
    {
        $employee = $this->user();
        $hr = $this->user('HR Admin');

        $this->actingAs($hr)->post('/admin/corrections/absence', ['user_id' => $employee->id, 'work_date' => '2026-12-02',
            'reason' => 'Jury duty', 'evidence_note' => 'Summons copy seen'])->assertSessionHasNoErrors();

        $day = AttendanceDay::firstOrFail();
        $this->assertSame('authorized_absence', $day->day_status);
        $this->assertSame('Summons copy seen', $day->note);
        $this->assertTrue(AuditLog::where('action', 'attendance.authorized_absence')->where('reason', 'Jury duty')->exists());

        $this->assertSame(1, app(DashboardService::class)->overview()['on_leave']);
        $report = app(ReportService::class)->run('absences', ['from' => '2026-12-02', 'to' => '2026-12-02']);
        $this->assertSame(1, $report['totals']['Authorised absence']);

        // Not over a real check-in.
        $other = $this->user();
        AttendanceDay::create(['user_id' => $other->id, 'work_date' => '2026-12-02', 'opened_at' => '2026-12-02 09:00:00', 'status' => 'open', 'day_status' => 'present']);
        $this->actingAs($hr)->post('/admin/corrections/absence', ['user_id' => $other->id, 'work_date' => '2026-12-02', 'reason' => 'x x'])
            ->assertSessionHasErrors('work_date');
    }
}
