<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\CorrectionRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\AppealDecided;
use App\Services\ReviewService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\InteractsWithFace;
use Tests\Concerns\InteractsWithGps;
use Tests\TestCase;

/** Appeals of pending / rejected scans. Fake people and fake faces only. */
class AttendanceAppealTest extends TestCase
{
    use InteractsWithFace, InteractsWithGps, RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->setUpOffice();
        $this->setUpFace();
        WorkSchedule::create(['name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-02 08:55:00');
        $this->hr = User::factory()->create()->assignRole('HR Admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(array $attrs = []): User
    {
        return $this->registerFace(User::factory()->create($attrs + ['name' => 'Test Worker'])->assignRole('Employee'), 640);
    }

    /** A face-mismatch check-in: rejected, waiting for HR review. */
    private function rejectedScan(User $user): AttendanceRecord
    {
        $this->actingAs($user)
            ->withSession(['attendance_nonce' => ['value' => 'n', 'expires_at' => now()->addMinutes(2)->timestamp]])
            ->post('/attendance', ['nonce' => 'n', 'selfie' => $this->selfie(641)] + $this->goodGps());

        return AttendanceRecord::where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    private function appeal(User $user, AttendanceRecord $record, string $reason = 'It was me, bad light at the gate')
    {
        return $this->actingAs($user)->post('/corrections', ['record_id' => $record->id, 'reason' => $reason]);
    }

    public function test_off_by_default_no_appeal_option_and_the_endpoint_is_closed(): void
    {
        $worker = $this->employee();
        $record = $this->rejectedScan($worker);

        $this->actingAs($worker)->get('/my-attendance')->assertOk()->assertDontSee('Appeal check-in');
        $this->appeal($worker, $record)->assertNotFound();
        $this->assertSame(0, CorrectionRequest::count());
    }

    public function test_employee_appeals_from_my_attendance_without_seeing_scores(): void
    {
        Setting::put('appeals_enabled', true);
        $worker = $this->employee();
        $record = $this->rejectedScan($worker);
        $this->assertStringContainsString('score', (string) $record->review_reason); // the HR text has one...

        $page = $this->actingAs($worker)->get('/my-attendance')->assertOk()
            ->assertSeeInOrder(['Appeal check-in at 08:55', '(Rejected face mismatch)']);
        $this->assertStringNotContainsStringIgnoringCase('score', $page->getContent()); // ...the employee never sees it

        $this->appeal($worker, $record)->assertRedirect('/my-attendance?month=2026-12');

        $appeal = CorrectionRequest::firstOrFail();
        $this->assertTrue($appeal->isAppeal());
        $this->assertSame($record->id, $appeal->attendance_record_id);
        $this->assertSame('pending', $appeal->status);
        $this->assertTrue(AuditLog::where('action', 'correction.appeal_requested')->where('reason', 'It was me, bad light at the gate')->exists());
        $this->actingAs($worker)->get('/my-attendance')->assertSee('Request sent to HR')->assertDontSee('Appeal check-in');
    }

    public function test_one_pending_request_per_date_and_reason_is_required(): void
    {
        Setting::put('appeals_enabled', true);
        $worker = $this->employee();
        $record = $this->rejectedScan($worker);

        $this->appeal($worker, $record, 'no')->assertSessionHasErrors('reason'); // min 5
        $this->appeal($worker, $record, str_repeat('x', 1001))->assertSessionHasErrors('reason');
        $this->appeal($worker, $record)->assertSessionHasNoErrors();
        $this->appeal($worker, $record)->assertSessionHasErrors(); // already pending for this date

        // A correction request for the same date is refused too (shared rule).
        $this->actingAs($worker)->post('/corrections', ['work_date' => '2026-12-02', 'check_in' => '08:50', 'reason' => 'Forgot to scan'])
            ->assertSessionHasErrors('work_date');
        $this->assertSame(1, CorrectionRequest::count());
    }

    public function test_scans_outside_the_corrections_window_cannot_be_appealed(): void
    {
        Setting::put('appeals_enabled', true);
        $worker = $this->employee();
        $record = $this->rejectedScan($worker);

        Carbon::setTestNow(now()->addDays(config('attendance.corrections.max_days_back') + 1));
        $this->appeal($worker, $record)->assertSessionHasErrors('reason');
        $this->assertSame(0, CorrectionRequest::count());
    }

    public function test_employees_only_ever_see_and_appeal_their_own_scans(): void
    {
        Setting::put('appeals_enabled', true);
        $alice = $this->employee(['name' => 'Alice Test']);
        $bob = $this->employee(['name' => 'Bob Test']);
        $aliceRecord = $this->rejectedScan($alice);
        $this->appeal($alice, $aliceRecord);

        $this->appeal($bob, $aliceRecord)->assertNotFound();
        $this->actingAs($bob)->get('/corrections')->assertOk()->assertDontSee('appeal of check-in');
        $this->actingAs($bob)->get('/my-attendance')->assertDontSee('Appeal check-in');
        $this->assertSame(1, CorrectionRequest::count());
    }

    public function test_verified_and_already_approved_scans_are_not_appealable(): void
    {
        Setting::put('appeals_enabled', true);
        $worker = $this->employee();
        $record = $this->rejectedScan($worker);
        app(ReviewService::class)->approve($record, 'Checked the photos', $this->hr);

        $this->appeal($worker, $record)->assertSessionHasErrors('reason');
        $this->actingAs($worker)->get('/my-attendance')->assertDontSee('Appeal check-in');
    }

    public function test_hr_approves_a_scan_still_waiting_for_review_through_the_review_service(): void
    {
        Notification::fake();
        Setting::put('appeals_enabled', true);
        $worker = $this->employee(['email' => 'worker@test.invalid.example']);
        $record = $this->rejectedScan($worker);
        $this->appeal($worker, $record);
        $appeal = CorrectionRequest::firstOrFail();

        $this->actingAs($this->hr)->post("/admin/corrections/{$appeal->id}/approve", ['decision_reason' => 'Photos match'])
            ->assertSessionHasNoErrors();

        $record->refresh();
        $this->assertSame('approved', $record->review_decision);
        $this->assertSame('present_on_time', $record->status);
        $this->assertSame('present', AttendanceDay::firstOrFail()->day_status);
        $this->assertSame('approved', $appeal->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'attendance.review_approved')->where('reason', 'like', 'Appeal #'.$appeal->id.':%')->exists());
        $this->assertTrue(AuditLog::where('action', 'correction.approved')->where('reason', 'Photos match')->exists());

        Notification::assertSentTo($worker, AppealDecided::class, function (AppealDecided $n, array $channels) use ($worker) {
            $this->assertSame(['database', 'mail'], $channels);
            $this->assertSame('Your appeal for the check-in at 08:55 on 2026-12-02 was approved. HR comment: Photos match', $n->toText($worker));
            $this->assertStringNotContainsStringIgnoringCase('score', json_encode($n->toArray($worker)));

            return true;
        });
        Notification::assertNotSentTo($this->hr, AppealDecided::class);
    }

    public function test_hr_approves_a_scan_it_had_already_rejected_through_a_correction(): void
    {
        Notification::fake();
        Setting::put('appeals_enabled', true);
        $worker = $this->employee();
        $record = $this->rejectedScan($worker);
        app(ReviewService::class)->reject($record, 'Face does not match', $this->hr);
        $this->assertSame('absent', AttendanceDay::firstOrFail()->day_status);

        $this->appeal($worker, $record);
        $appeal = CorrectionRequest::firstOrFail();
        $this->actingAs($this->hr)->post("/admin/corrections/{$appeal->id}/approve", ['decision_reason' => 'Employee showed ID at reception'])
            ->assertSessionHasNoErrors();

        $this->assertNotNull($record->fresh()->superseded_at); // never edited, replaced
        $new = AttendanceRecord::where('source', 'manual_correction')->firstOrFail();
        $this->assertSame($appeal->id, $new->correction_request_id);
        $this->assertSame('08:55', $new->server_time->format('H:i'));
        $this->assertSame('present', AttendanceDay::firstOrFail()->day_status);
        Notification::assertSentTo($worker, AppealDecided::class, fn ($n) => $n->appeal['status'] === 'approved');
    }

    public function test_hr_rejects_with_a_mandatory_note_and_the_scan_is_left_alone(): void
    {
        Notification::fake();
        Setting::put('appeals_enabled', true);
        $worker = $this->employee();
        $record = $this->rejectedScan($worker);
        $this->appeal($worker, $record);
        $appeal = CorrectionRequest::firstOrFail();

        $this->actingAs($this->hr)->post("/admin/corrections/{$appeal->id}/reject", [])->assertSessionHasErrors('decision_reason');
        $this->actingAs($this->hr)->post("/admin/corrections/{$appeal->id}/reject", ['decision_reason' => 'Photo shows someone else'])
            ->assertSessionHasNoErrors();

        $this->assertSame('rejected', $appeal->fresh()->status);
        $this->assertSame($this->hr->id, $appeal->fresh()->decided_by);
        $this->assertTrue($record->fresh()->needs_review); // still in the review queue for its own decision
        $this->assertTrue(AuditLog::where('action', 'correction.rejected')->where('reason', 'Photo shows someone else')->exists());
        Notification::assertSentTo($worker, AppealDecided::class, fn ($n) => $n->appeal['status'] === 'rejected');
    }

    public function test_employee_without_a_valid_email_still_gets_the_in_app_message(): void
    {
        Setting::put('appeals_enabled', true);
        $worker = $this->employee(['email' => 'not-an-email']);
        $record = $this->rejectedScan($worker);
        $this->appeal($worker, $record);
        $appeal = CorrectionRequest::firstOrFail();

        $this->actingAs($this->hr)->post("/admin/corrections/{$appeal->id}/approve", ['decision_reason' => 'Photos match'])
            ->assertSessionHasNoErrors();

        $stored = $worker->notifications()->firstOrFail();
        $this->assertSame(AppealDecided::class, $stored->type);
        $this->assertSame('approved', $stored->data['status']);
        $this->actingAs($worker)->get('/dashboard')->assertSee('new');
        $this->actingAs($worker)->get('/corrections')->assertSee('Photos match')->assertSee('appeal of check-in');
    }

    public function test_a_broken_mailer_never_fails_the_hr_decision(): void
    {
        Setting::put('appeals_enabled', true);
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'does-not-exist']]);
        $worker = $this->employee(['email' => 'worker@example.org']);
        $record = $this->rejectedScan($worker);
        $this->appeal($worker, $record);
        $appeal = CorrectionRequest::firstOrFail();

        $this->actingAs($this->hr)->post("/admin/corrections/{$appeal->id}/approve", ['decision_reason' => 'Photos match'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('approved', $appeal->fresh()->status);
        $this->assertSame(1, $worker->notifications()->count()); // in-app copy still stored
    }

    public function test_hr_sees_appeals_in_corrections_with_links_to_existing_tools_and_no_scores(): void
    {
        Setting::put('appeals_enabled', true);
        $worker = $this->employee();
        $record = $this->rejectedScan($worker);
        $this->appeal($worker, $record);

        $page = $this->actingAs($this->hr)->get('/admin/corrections')->assertOk()
            ->assertSee('Appeal')
            ->assertSee('Rejected face mismatch')
            ->assertSee(route('admin.days.show', $record->attendance_day_id), false);
        $this->assertStringNotContainsStringIgnoringCase('score', $page->getContent());
    }

    public function test_setting_can_be_switched_on(): void
    {
        $super = User::factory()->create()->assignRole('Super Admin');
        $this->actingAs($super)->get('/admin/settings')->assertSee('Appeals');

        $form = collect((new \ReflectionMethod(\App\Http\Controllers\Admin\SettingController::class, 'rules'))->invoke(new \App\Http\Controllers\Admin\SettingController))
            ->keys()->mapWithKeys(fn ($k) => [$k => Setting::get($k)])->all();
        $this->actingAs($super)->put('/admin/settings', ['appeals_enabled' => 1, 'reason' => 'Start appeals'] + $form)->assertSessionHasNoErrors();

        $this->assertTrue(Setting::get('appeals_enabled'));
    }
}
