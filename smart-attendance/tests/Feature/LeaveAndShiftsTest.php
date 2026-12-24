<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AuditLog;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** Leave types, employee leave requests and the close-day dry run. 2026-12-02 is a Wednesday. */
class LeaveAndShiftsTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create([
            'name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true,
        ]);
        $this->hr = User::factory()->create()->assignRole('HR Admin');
        Carbon::setTestNow('2026-12-02 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(): User
    {
        return User::factory()->create()->assignRole('Employee');
    }

    /** A real 1x1 PNG, as the signature pad sends it. */
    public const SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private function ask(User $user, array $data = [])
    {
        return $this->actingAs($user)->post('/my-leave', $data + [
            'type' => 'annual', 'start_date' => '2026-12-10', 'end_date' => '2026-12-11', 'note' => 'Family trip',
            'company' => 'Bluedale Integrated (M) Sdn. Bhd.', 'signature' => self::SIGNATURE,
            'proofs' => [\Illuminate\Http\UploadedFile::fake()->image('proof.jpg')], // proof is required since R11
        ]);
    }

    // ---------- close-day dry run ----------

    public function test_dry_run_writes_nothing_and_lists_what_would_change(): void
    {
        $this->hr->update(['employee_id' => 'T-001']);
        $absent = tap($this->employee())->update(['employee_id' => 'T-002']);
        $onLeave = tap($this->employee())->update(['employee_id' => 'T-003']);
        $staleUser = tap($this->employee())->update(['employee_id' => 'T-004']);
        Leave::create(['user_id' => $onLeave->id, 'type' => 'annual', 'start_date' => '2026-12-02', 'end_date' => '2026-12-02', 'status' => 'approved']);
        $stale = AttendanceDay::create(['user_id' => $staleUser->id, 'work_date' => '2026-11-30', 'opened_at' => '2026-11-30 09:00:00', 'status' => 'open']);
        Carbon::setTestNow('2026-12-02 23:59:00');
        $daysBefore = AttendanceDay::count();
        $auditsBefore = AuditLog::count();

        $this->assertSame(0, Artisan::call('attendance:close-day', ['--date' => '2026-12-02', '--dry-run' => true]));
        $out = Artisan::output();

        $this->assertStringContainsString('[dry run] 2026-12-02 would write: absent=3, holiday=0, on_leave=1, pending_review=0, skipped_shift_not_over=0, missing_checkout=1', $out);
        foreach (['T-001 .* absent', 'T-002 .* absent', 'T-003 .* on_leave', 'T-004 .*2026-12-02 .* absent', 'T-004 .*2026-11-30 .* open -> missing_checkout'] as $line) {
            $this->assertMatchesRegularExpression("/{$line}/", $out);
        }

        $this->assertSame($daysBefore, AttendanceDay::count());
        $this->assertSame($auditsBefore, AuditLog::count());
        $this->assertSame('open', $stale->fresh()->status);
    }

    public function test_real_run_writes_exactly_what_the_dry_run_showed(): void
    {
        $user = $this->employee();
        Carbon::setTestNow('2026-12-02 23:59:00');

        $this->artisan('attendance:close-day', ['--date' => '2026-12-02', '--dry-run' => true])->assertSuccessful();
        $this->artisan('attendance:close-day', ['--date' => '2026-12-02'])
            ->expectsOutput('2026-12-02: absent=2, holiday=0, on_leave=0, pending_review=0, skipped_shift_not_over=0, missing_checkout=0')
            ->assertSuccessful();

        $this->assertSame('absent', AttendanceDay::where('user_id', $user->id)->value('day_status'));
        $this->assertTrue(AuditLog::where('action', 'attendance.close_day')->exists());
    }

    // ---------- employee leave requests ----------

    public function test_leave_requests_are_off_by_default(): void
    {
        $user = $this->employee();

        $this->assertFalse((bool) Setting::get('leave_requests_enabled'));
        $this->actingAs($user)->get('/my-leave')->assertNotFound();
        $this->ask($user)->assertNotFound();
        $this->actingAs($user)->get('/dashboard')->assertDontSee('My leave');
        $this->assertSame(0, Leave::count());
    }

    public function test_employee_requests_leave_for_themselves_only(): void
    {
        Setting::put('leave_requests_enabled', true);
        $user = $this->employee();
        $other = $this->employee();

        $this->actingAs($user)->get('/dashboard')->assertSee('My leave');
        $this->ask($user, ['user_id' => $other->id, 'status' => 'approved'])->assertRedirect('/my-leave');

        $leave = Leave::sole();
        $this->assertSame($user->id, (int) $leave->user_id);
        $this->assertSame('pending', $leave->status);
        $this->assertNull($leave->approved_by);
        $this->assertTrue(AuditLog::where('action', 'leave.created')->exists());

        $this->actingAs($other)->get('/my-leave')->assertOk()->assertDontSee('10 Dec 2026');
        $this->actingAs($user)->get('/my-leave')->assertOk()->assertSee('10 Dec 2026');
    }

    public function test_overlapping_and_out_of_window_requests_are_refused(): void
    {
        Setting::put('leave_requests_enabled', true);
        $user = $this->employee();
        $this->ask($user);

        $this->ask($user, ['start_date' => '2026-12-11', 'end_date' => '2026-12-12'])->assertSessionHasErrors('start_date');
        $this->ask($user, ['start_date' => '2026-10-01', 'end_date' => '2026-10-01'])->assertSessionHasErrors('start_date');
        $this->ask($user, ['start_date' => '2026-12-12', 'end_date' => '2026-12-11'])->assertSessionHasErrors('end_date');
        $this->ask($user, ['type' => 'made_up', 'start_date' => '2026-12-20', 'end_date' => '2026-12-20'])->assertSessionHasErrors('type');
        $this->assertSame(1, Leave::count());

        // A withdrawn request no longer blocks the dates.
        $this->actingAs($user)->post('/my-leave/'.Leave::sole()->id.'/cancel')->assertRedirect('/my-leave');
        $this->ask($user, ['start_date' => '2026-12-11', 'end_date' => '2026-12-12'])->assertSessionHasNoErrors();
    }

    public function test_employee_can_withdraw_only_their_own_pending_request(): void
    {
        Setting::put('leave_requests_enabled', true);
        $user = $this->employee();
        $other = $this->employee();
        $this->ask($user);
        $leave = Leave::sole();

        $this->actingAs($other)->post("/my-leave/{$leave->id}/cancel")->assertNotFound();
        $this->assertSame('pending', $leave->fresh()->status);

        $leave->update(['status' => 'approved']);
        $this->actingAs($user)->post("/my-leave/{$leave->id}/cancel")->assertSessionHasErrors('reason');
        $this->assertSame('approved', $leave->fresh()->status);

        $leave->update(['status' => 'pending']);
        $this->actingAs($user)->post("/my-leave/{$leave->id}/cancel");
        $this->assertSame('cancelled', $leave->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'leave.cancelled')->exists());
    }

    public function test_hr_approval_of_a_request_makes_close_day_record_on_leave(): void
    {
        Setting::put('leave_requests_enabled', true);
        $user = $this->employee();
        $this->ask($user, ['start_date' => '2026-12-02', 'end_date' => '2026-12-02']);
        $leave = Leave::sole();

        // Two steps in the app too: HR signs the HOD step, another HR person the Management step.
        $this->actingAs($this->hr)->post("/admin/leaves/{$leave->id}/approve", ['reason' => 'OK', 'signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $this->assertSame('pending', $leave->fresh()->status);
        $second = User::factory()->create()->assignRole('HR Admin');
        $this->actingAs($second)->post("/admin/leaves/{$leave->id}/approve", ['reason' => 'OK', 'signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $this->assertSame($second->id, (int) $leave->fresh()->approved_by);

        Carbon::setTestNow('2026-12-02 23:59:00');
        $this->artisan('attendance:close-day', ['--date' => '2026-12-02'])->assertSuccessful();
        $this->assertSame('on_leave', AttendanceDay::where('user_id', $user->id)->value('day_status'));
    }

    public function test_settings_form_switches_leave_requests_on(): void
    {
        $admin = User::factory()->create()->assignRole('Super Admin');
        $payload = collect(config('attendance.defaults'))->except(['office_latitude', 'office_longitude'])
            ->filter(fn ($v) => ! is_bool($v))->all();

        $this->actingAs($admin)->get('/admin/settings')->assertOk()->assertSee('Leave requests');
        $this->actingAs($admin)->put('/admin/settings', $payload + ['leave_requests_enabled' => '1', 'reason' => 'Pilot'])
            ->assertSessionHasNoErrors();

        $this->assertTrue((bool) Setting::get('leave_requests_enabled'));
    }

    // ---------- leave types ----------

    public function test_built_in_types_apply_until_hr_adds_one(): void
    {
        $user = $this->employee();
        $this->actingAs($this->hr)->post('/admin/leaves', [
            'user_id' => $user->id, 'type' => 'sick', 'start_date' => '2026-12-03', 'end_date' => '2026-12-03', 'status' => 'approved',
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, LeaveType::count());
        $this->assertSame(Leave::TYPES, array_keys(LeaveType::choices()));
    }

    public function test_leave_set_up_pages_live_under_settings_and_leave_records_starts_with_the_filters(): void
    {
        $this->actingAs($this->hr)->get('/admin/leave-types')->assertOk()->assertSee('aria-label="Settings pages"', false)
            ->assertSee('data-testid="leave-types"', false)->assertSee('Leave rules')->assertSee('SOP videos');

        $page = $this->actingAs($this->hr)->get('/admin/leaves')->assertOk()
            ->assertDontSee('data-testid="leave-types"', false)->assertDontSee('Leave rules')->assertSee('+ Record leave');
        $html = $page->getContent();
        $this->assertLessThan(strpos($html, 'data-testid="record-leave"'), strpos($html, 'data-testid="leave-filters"'));

        $this->actingAs($this->employee())->get('/admin/leave-types')->assertForbidden();
    }

    public function test_adding_a_type_keeps_built_ins_and_switched_off_types_are_refused(): void
    {
        $user = $this->employee();
        $this->actingAs($this->hr)->post('/admin/leave-types', ['key' => 'maternity', 'name' => 'Maternity'])->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing([...Leave::TYPES, 'maternity'], LeaveType::pluck('key')->all());
        $this->actingAs($this->hr)->get('/admin/leave-types')->assertSee('Maternity');

        $sick = LeaveType::where('key', 'sick')->sole();
        $this->actingAs($this->hr)->post("/admin/leave-types/{$sick->id}/toggle")->assertSessionHasNoErrors();
        $this->assertFalse($sick->fresh()->active);

        $store = fn ($type) => $this->actingAs($this->hr)->post('/admin/leaves', [
            'user_id' => $user->id, 'type' => $type, 'start_date' => '2026-12-03', 'end_date' => '2026-12-03', 'status' => 'pending',
        ]);
        $store('sick')->assertSessionHasErrors('type');
        $store('maternity')->assertSessionHasNoErrors();
        $this->assertTrue(AuditLog::where('action', 'leave_type.deactivated')->exists());
    }

    public function test_last_active_type_cannot_be_switched_off_and_bad_keys_are_refused(): void
    {
        $this->actingAs($this->hr)->post('/admin/leave-types', ['key' => 'Bad Key!', 'name' => 'x'])->assertSessionHasErrors('key');
        $this->actingAs($this->hr)->post('/admin/leave-types', ['key' => 'annual', 'name' => 'Annual'])->assertSessionHasNoErrors();

        LeaveType::where('key', '!=', 'annual')->update(['active' => false]);
        $annual = LeaveType::where('key', 'annual')->sole();
        $this->actingAs($this->hr)->post("/admin/leave-types/{$annual->id}/toggle")->assertSessionHasErrors('name');
        $this->assertTrue($annual->fresh()->active);
    }

    public function test_employees_cannot_manage_leave_types(): void
    {
        $this->actingAs($this->employee())->post('/admin/leave-types', ['key' => 'x', 'name' => 'X'])->assertForbidden();
        $this->assertSame(0, LeaveType::count());
    }
}
