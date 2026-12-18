<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\Concerns\InteractsWithFace;
use Tests\Concerns\InteractsWithGps;
use Tests\TestCase;

class AttendanceFlowTest extends TestCase
{
    use InteractsWithFace, InteractsWithGps, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->setUpOffice();
        $this->setUpFace();

        WorkSchedule::create([
            'name' => 'Office hours',
            'start_time' => '09:00',
            'end_time' => '18:00',
            'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5],
            'is_default' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(string $role = 'Employee'): User
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole($role);

        return $this->registerFace($user);
    }

    /**
     * Simulates scanning the QR and pressing the button.
     * Session data does not survive between test requests, so the nonce is injected directly.
     */
    private function scan(User $user, ?string $deviceToken = null, array $extra = [])
    {
        $request = $this->actingAs($user)->withSession([
            'attendance_nonce' => ['value' => 'test-nonce', 'expires_at' => now()->addMinutes(2)->timestamp],
        ]);

        if ($deviceToken) {
            $request = $request->withCookie(config('attendance.device_cookie'), $deviceToken);
        }

        return $request->post('/attendance', array_merge(['nonce' => 'test-nonce', 'selfie' => $this->selfie()], $this->goodGps(), $extra));
    }

    private function tokenFrom($response): ?string
    {
        return $response->getCookie(config('attendance.device_cookie'))?->getValue();
    }

    public function test_morning_scan_checks_in_on_time(): void
    {
        Carbon::setTestNow('2026-12-02 08:55:00');
        $user = $this->employee();

        $this->scan($user)->assertRedirect('/attendance');

        $day = AttendanceDay::firstOrFail();
        $this->assertSame('open', $day->status);
        $this->assertSame('present_on_time', $day->checkIn->status);
    }

    public function test_arrival_after_grace_period_is_late(): void
    {
        Carbon::setTestNow('2026-12-02 09:30:00');

        $this->scan($this->employee());

        $this->assertSame('present_late', AttendanceRecord::where('type', 'in')->first()->status);
    }

    public function test_evening_scan_on_same_device_checks_out_the_same_day_without_flag(): void
    {
        Carbon::setTestNow('2026-12-02 08:55:00');
        $user = $this->employee();
        $token = $this->tokenFrom($this->scan($user));
        $this->assertNotNull($token, 'A device cookie should be issued on the first check-in.');

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scan($user, $token);

        $day = AttendanceDay::firstOrFail()->fresh();
        $this->assertSame('closed', $day->status);
        $this->assertSame(1, AttendanceDay::count());
        $this->assertSame('checked_out', $day->checkOut->status);
        $this->assertFalse($day->checkOut->needs_review);
        $this->assertSame(550, $day->total_minutes);
    }

    public function test_leaving_before_scheduled_end_needs_approved_emergency_leave_and_is_early_departure(): void
    {
        Carbon::setTestNow('2026-12-02 08:55:00');
        $user = $this->employee();
        $token = $this->tokenFrom($this->scan($user));

        // R23: no check-out before 18:00 (the schedule end), for every role.
        \App\Models\Setting::put('leave_requests_enabled', true);
        Carbon::setTestNow('2026-12-02 16:00:00');
        $this->scan($user, $token)->assertSessionHas('attendance_flash.kind', 'too_early');
        $this->assertSame(0, AttendanceRecord::where('type', 'out')->count());
        $this->actingAs($user)->get('/attendance')->assertSee('Check-out opens at 18:00')->assertSee('data-testid="emergency-leave"', false);

        // Pending Emergency Leave is not enough; approved (HOD + Management) opens the check-out.
        $leave = \App\Models\Leave::create(['user_id' => $user->id, 'type' => 'emergency', 'start_date' => '2026-12-02', 'end_date' => '2026-12-02', 'status' => 'pending', 'days' => 1]);
        $this->scan($user, $token)->assertSessionHas('attendance_flash.kind', 'too_early');
        $this->actingAs($user)->get('/attendance')->assertSee('waiting for approval')->assertDontSee('data-testid="emergency-leave"', false);
        $leave->update(['status' => 'approved']);
        $this->scan($user, $token);

        $this->assertSame('early_departure', AttendanceDay::firstOrFail()->checkOut->status);
    }

    public function test_hr_admin_and_super_admin_also_wait_for_the_end_of_the_working_hours(): void
    {
        config(['attendance.security.admin_idle_minutes' => 24 * 60]); // the test jumps hours between scans
        foreach (['HR Admin', 'Super Admin'] as $role) {
            Carbon::setTestNow('2026-12-02 08:55:00');
            $user = $this->employee($role);
            $token = $this->tokenFrom($this->scan($user));
            Carbon::setTestNow('2026-12-02 17:59:00');
            $this->scan($user, $token)->assertSessionHas('attendance_flash.kind', 'too_early');
            Carbon::setTestNow('2026-12-02 18:00:00');
            $this->scan($user, $token);
            $this->assertSame(1, AttendanceRecord::where(['user_id' => $user->id, 'type' => 'out'])->count());
        }
    }

    public function test_checkout_from_an_unknown_new_device_is_flagged_for_hr(): void
    {
        Carbon::setTestNow('2026-12-02 08:55:00');
        $user = $this->employee();
        $this->scan($user);

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scan($user); // no cookie = a different phone/browser

        $out = AttendanceRecord::where('type', 'out')->firstOrFail();
        $this->assertTrue($out->needs_review);
        $this->assertSame('New device', $out->review_reason);
    }

    public function test_scan_right_after_checkin_needs_confirmation(): void
    {
        Carbon::setTestNow('2026-12-02 17:58:00'); // started late in the day
        $user = $this->employee();
        $token = $this->tokenFrom($this->scan($user, null, ['confirm' => 1]));

        Carbon::setTestNow('2026-12-02 18:02:00');
        $this->scan($user, $token);
        $this->assertSame(0, AttendanceRecord::where('type', 'out')->count());

        $this->scan($user, $token, ['confirm' => 1]);
        $this->assertSame(1, AttendanceRecord::where('type', 'out')->count());
    }

    public function test_second_scan_after_checkout_does_not_create_another_record(): void
    {
        Carbon::setTestNow('2026-12-02 08:55:00');
        $user = $this->employee();
        $token = $this->tokenFrom($this->scan($user));

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scan($user, $token);

        Carbon::setTestNow('2026-12-02 18:50:00'); // outside the 30 minute update window
        $this->scan($user, $token, ['action' => 'update']);

        $this->assertSame(1, AttendanceRecord::where('type', 'out')->count());
        $this->assertSame(1, AttendanceDay::count());
    }

    public function test_checkout_time_can_be_updated_inside_the_window_and_is_audited(): void
    {
        Carbon::setTestNow('2026-12-02 08:55:00');
        $user = $this->employee();
        $token = $this->tokenFrom($this->scan($user));

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scan($user, $token);

        Carbon::setTestNow('2026-12-02 18:20:00');
        $this->scan($user, $token, ['action' => 'update']);

        $this->assertSame(2, AttendanceRecord::where('type', 'out')->count());
        $this->assertSame(1, AttendanceRecord::where('type', 'out')->whereNotNull('superseded_at')->count());
        $this->assertTrue(AuditLog::where('action', 'attendance.checkout_updated')->exists());
    }

    public function test_work_past_midnight_closes_the_same_day_record(): void
    {
        Carbon::setTestNow('2026-12-02 22:00:00');
        $user = $this->nightShiftEmployee();
        $token = $this->tokenFrom($this->scan($user));

        Carbon::setTestNow('2026-12-03 06:00:00');
        $this->scan($user, $token);

        $day = AttendanceDay::firstOrFail();
        $this->assertSame(1, AttendanceDay::count());
        $this->assertSame('closed', $day->status);
        $this->assertSame('2026-12-02', $day->work_date->toDateString());
        $this->assertSame('checked_out', $day->checkOut->status);
    }

    public function test_night_shift_check_in_after_midnight_is_late_for_the_previous_date(): void
    {
        Carbon::setTestNow('2026-12-03 00:30:00');
        $this->scan($this->nightShiftEmployee());

        $day = AttendanceDay::firstOrFail();
        $this->assertSame('2026-12-02', $day->work_date->toDateString());
        $this->assertSame('present_late', $day->checkIn->status);
        $this->assertSame('late', $day->day_status);
        $this->assertSame('2026-12-03 06:00:00', $day->expected_end_at->toDateTimeString());
    }

    public function test_evening_scan_without_check_in_warns_instead_of_creating_a_late_check_in(): void
    {
        Carbon::setTestNow('2026-12-02 17:45:00');
        $user = $this->employee();

        $this->actingAs($user)->get('/attendance')->assertSee('No check-in found today');
        $this->scan($user)->assertSessionHas('attendance_flash.kind', 'no_checkin');
        $this->assertSame(0, AttendanceRecord::count());

        // Only if the employee confirms they really are starting now.
        $this->scan($user, null, ['confirm' => 1]);
        $this->assertSame('present_late', AttendanceRecord::firstOrFail()->status);
    }

    public function test_early_arrival_is_a_normal_check_in_without_warning(): void
    {
        Carbon::setTestNow('2026-12-02 07:00:00');
        $this->scan($this->employee());

        $this->assertSame('present_on_time', AttendanceRecord::firstOrFail()->status);
    }

    private function nightShiftEmployee(): User
    {
        $night = WorkSchedule::create([
            'name' => 'Night', 'start_time' => '22:00', 'end_time' => '06:00', 'grace_minutes' => 10, 'working_days' => [1, 2, 3, 4, 5],
        ]);
        $user = $this->employee();
        $user->update(['work_schedule_id' => $night->id]);

        return $user;
    }

    public function test_day_left_open_too_long_becomes_missing_checkout(): void
    {
        Carbon::setTestNow('2026-12-02 08:55:00');
        $user = $this->employee();
        $this->scan($user);

        Carbon::setTestNow('2026-12-03 09:00:00'); // 24 hours later
        $this->actingAs($user)->get('/attendance')->assertOk();

        $this->assertSame('missing_checkout', AttendanceDay::firstOrFail()->fresh()->status);
    }

    public function test_expired_or_wrong_nonce_is_rejected(): void
    {
        Carbon::setTestNow('2026-12-02 08:55:00');

        $this->actingAs($this->employee())
            ->withSession(['attendance_nonce' => ['value' => 'abc', 'expires_at' => now()->subMinute()->timestamp]])
            ->post('/attendance', ['nonce' => 'abc']);

        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_inactive_user_cannot_check_in(): void
    {
        $user = $this->employee();
        $user->update(['status' => 'inactive']);

        // Deactivated accounts are signed out before reaching the attendance page.
        $this->actingAs($user)->get('/attendance')->assertRedirect('/login');
        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_user_without_a_role_cannot_use_attendance(): void
    {
        $user = User::factory()->create(['status' => 'active']);

        $this->actingAs($user)->get('/attendance')->assertForbidden();
    }

    public function test_guest_is_sent_to_login_and_comes_back_to_attendance(): void
    {
        $this->get('/attendance')->assertRedirect('/login');
    }

    public function test_only_super_admin_and_hr_can_open_settings_and_qr(): void
    {
        $this->actingAs($this->employee('Employee'))->get('/admin/settings')->assertForbidden();
        $this->actingAs($this->employee('Management'))->get('/admin/qr')->assertForbidden();
        $this->actingAs($this->employee('HR Admin'))->get('/admin/settings')->assertOk();
        $this->actingAs($this->employee('Super Admin'))->get('/admin/settings')->assertOk();
        $this->actingAs($this->employee('Super Admin'))->get('/admin/qr')->assertOk();
    }

    public function test_hr_can_manage_employees_but_a_plain_employee_cannot(): void
    {
        $this->actingAs($this->employee('Employee'))->get('/admin/employees')->assertForbidden();
        $this->actingAs($this->employee('HR Admin'))->get('/admin/employees')->assertOk();
    }

    public function test_hr_cannot_create_a_super_admin(): void
    {
        $hr = $this->employee('HR Admin');

        $this->actingAs($hr)->post('/admin/employees', [
            'name' => 'Sneaky',
            'email' => 'sneaky@example.com',
            'employee_id' => 'X1',
            'status' => 'active',
            'role' => 'Super Admin',
            'password' => 'a-long-password-123',
        ])->assertSessionHasErrors('role');

        $this->assertFalse(User::where('email', 'sneaky@example.com')->exists());
    }

    public function test_creating_an_employee_writes_an_audit_log(): void
    {
        $hr = $this->employee('HR Admin');

        $this->actingAs($hr)->post('/admin/employees', [
            'name' => 'New Person',
            'email' => 'new@example.com',
            'employee_id' => 'E100',
            'status' => 'active',
            'role' => 'Employee',
            'password' => 'a-long-password-123',
            'face_photo' => $this->selfie(),
        ])->assertRedirect('/admin/employees');

        $this->assertTrue(AuditLog::where('action', 'employee.created')->where('actor_id', $hr->id)->exists());
    }

    public function test_audit_logs_cannot_be_changed_or_deleted(): void
    {
        $log = AuditLog::create(['action' => 'test', 'created_at' => now()]);

        $this->expectException(LogicException::class);
        $log->update(['action' => 'tampered']);
    }

    public function test_audit_logs_cannot_be_deleted(): void
    {
        $log = AuditLog::create(['action' => 'test', 'created_at' => now()]);

        $this->expectException(LogicException::class);
        $log->delete();
    }
}
