<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\EmployeeSchedule;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Models\WorkSchedule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithFace;
use Tests\TestCase;

class AdminFoundationTest extends TestCase
{
    use InteractsWithFace, RefreshDatabase;

    private WorkSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->schedule = WorkSchedule::factory()->create(['name' => 'Office hours', 'is_default' => true]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['status' => 'active'])->assignRole($role);
    }

    // ---------- page access matrix ----------

    public static function pageMatrix(): array
    {
        // page => roles allowed (others must get 403)
        $pages = [
            '/admin/employees' => ['Super Admin', 'HR Admin'],
            '/admin/employees/create' => ['Super Admin', 'HR Admin'],
            '/admin/employees/import' => ['Super Admin', 'HR Admin'],
            '/admin/departments' => ['Super Admin', 'HR Admin'],
            '/admin/schedules' => ['Super Admin', 'HR Admin'],
            '/admin/holidays' => ['Super Admin', 'HR Admin'],
            '/admin/leaves' => ['Super Admin', 'HR Admin'],
            '/admin/logs' => ['Super Admin', 'HR Admin'],
            '/admin/logs/audit' => ['Super Admin', 'HR Admin'],
            '/admin/logs/attendance' => ['Super Admin', 'HR Admin'],
            '/admin/reports' => ['Super Admin', 'HR Admin', 'Management'],
            '/admin/exports' => ['Super Admin', 'HR Admin', 'Management'],
            '/admin/corrections' => ['Super Admin', 'HR Admin'],
            '/admin/settings' => ['Super Admin', 'HR Admin'],
            '/admin/qr' => ['Super Admin', 'HR Admin'],
        ];

        $cases = [];
        foreach ($pages as $url => $allowed) {
            foreach (['Super Admin', 'HR Admin', 'Management', 'Employee'] as $role) {
                $cases["$role $url"] = [$role, $url, in_array($role, $allowed, true)];
            }
        }

        return $cases;
    }

    #[DataProvider('pageMatrix')]
    public function test_each_role_can_or_cannot_open_each_admin_page(string $role, string $url, bool $allowed): void
    {
        Holiday::factory()->create();
        Leave::factory()->create();
        AuditLog::create(['action' => 'seed', 'created_at' => now()]);

        $this->actingAs($this->user($role))->get($url)->assertStatus($allowed ? 200 : 403);
    }

    public function test_employee_edit_page_opens_with_devices_and_history(): void
    {
        $employee = $this->user('Employee');
        TrustedDevice::create(['user_id' => $employee->id, 'device_token_hash' => str_repeat('a', 64), 'label' => 'iPhone Safari']);
        EmployeeSchedule::factory()->create(['user_id' => $employee->id, 'work_schedule_id' => $this->schedule->id]);

        $this->actingAs($this->user('HR Admin'))->get("/admin/employees/{$employee->id}/edit")
            ->assertOk()->assertSee('iPhone Safari')->assertSee('Schedule history');
    }

    // ---------- roles ----------

    public function test_home_keeps_sop_videos_under_attendance_and_settings_only_in_the_menu(): void
    {
        $html = $this->actingAs($this->user('HR Admin'))->get('/dashboard')->assertOk()->getContent();
        $sop = strpos($html, route('sop.index'));
        $this->assertNotFalse($sop);
        $this->assertLessThan(strpos($html, 'Asset loans'), $sop);
        $this->assertStringNotContainsString('Settings and privacy', $html);
        $this->assertStringNotContainsString('Teams employees belong to.', $html); // People: top menu only
        $this->assertStringNotContainsString('Compare each scan selfie', $html); // Check photos: Settings menu only
        $this->assertStringNotContainsString('Record, approve, reject or cancel leave.', $html); // R32: home tiles show titles only
        $this->assertStringNotContainsString('leave forms: review, sign and approve', $html);
        $this->assertStringContainsString(route('admin.settings.edit'), $html); // top menu

        // Employees still reach the privacy notice from the account menu.
        $this->actingAs($this->user('Employee'))->get('/dashboard')->assertOk()->assertSee('Correction &amp; appeal', false)
            ->assertSee(route('sop.index'))->assertSee(route('privacy.show'))->assertDontSee(route('admin.settings.edit'));
    }

    public function test_review_and_corrections_are_one_home_tile_with_tabs(): void
    {
        $hr = $this->user('HR Admin');
        $this->actingAs($hr)->get('/dashboard')->assertSee('Review &amp; corrections', false)->assertDontSee('Employee requests and authorised absences.');
        foreach (['/admin/review', '/admin/corrections'] as $url) {
            $this->actingAs($hr)->get($url)->assertOk()->assertSee('aria-label="Review and corrections"', false)
                ->assertSee(route('admin.review.index'))->assertSee(route('admin.corrections.index'));
        }
    }

    public function test_people_pages_sit_under_settings_with_tabs(): void
    {
        $hr = $this->user('HR Admin');
        foreach (['/admin/employees', '/admin/departments', '/admin/schedules', '/admin/holidays'] as $url) {
            $this->actingAs($hr)->get($url)->assertOk()->assertSee('aria-label="People pages"', false)
                ->assertSee(route('admin.departments.index'))->assertSee(route('admin.holidays.index'));
        }
    }

    public function test_hr_cannot_edit_a_super_admin(): void
    {
        $hr = $this->user('HR Admin');
        $super = $this->user('Super Admin');

        $this->actingAs($hr)->get("/admin/employees/{$super->id}/edit")->assertForbidden();
        $this->actingAs($hr)->put("/admin/employees/{$super->id}", [
            'name' => 'Hacked', 'email' => $super->email, 'employee_id' => 'S1', 'status' => 'active', 'role' => 'Employee',
        ])->assertForbidden();

        $this->assertNotSame('Hacked', $super->fresh()->name);
    }

    public function test_hr_cannot_promote_an_employee_to_super_admin(): void
    {
        $employee = $this->user('Employee');

        $this->actingAs($this->user('HR Admin'))->put("/admin/employees/{$employee->id}", [
            'name' => $employee->name, 'email' => $employee->email, 'employee_id' => 'E9', 'status' => 'active', 'role' => 'Super Admin',
        ])->assertSessionHasErrors('role');

        $this->assertFalse($employee->fresh()->hasRole('Super Admin'));
    }

    public function test_hr_has_the_same_permissions_as_super_admin(): void
    {
        $this->assertEqualsCanonicalizing(
            $this->user('Super Admin')->getAllPermissions()->pluck('name')->all(),
            $this->user('HR Admin')->getAllPermissions()->pluck('name')->all(),
        );
    }

    // ---------- employees ----------

    public function test_changing_status_requires_a_reason_and_is_audited(): void
    {
        $hr = $this->user('HR Admin');
        $employee = $this->user('Employee');
        $payload = ['name' => $employee->name, 'email' => $employee->email, 'employee_id' => 'E1', 'status' => 'inactive', 'role' => 'Employee'];

        $this->actingAs($hr)->put("/admin/employees/{$employee->id}", $payload)->assertSessionHasErrors('reason');
        $this->assertSame('active', $employee->fresh()->status);

        $this->actingAs($hr)->put("/admin/employees/{$employee->id}", $payload + ['reason' => 'Left the company'])->assertRedirect();

        $this->assertSame('inactive', $employee->fresh()->status);
        $log = AuditLog::where('action', 'employee.updated')->latest('id')->first();
        $this->assertSame('active', $log->old_values['status']);
        $this->assertSame('inactive', $log->new_values['status']);
        $this->assertSame('Left the company', $log->reason);
    }

    public function test_deactivated_user_is_signed_out_and_cannot_log_in(): void
    {
        $employee = $this->user('Employee');
        $employee->update(['status' => 'inactive']);

        $this->actingAs($employee)->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();

        $this->post('/login', ['email' => $employee->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_revoking_a_device_requires_a_reason_and_is_audited(): void
    {
        $hr = $this->user('HR Admin');
        $employee = $this->user('Employee');
        $device = TrustedDevice::create(['user_id' => $employee->id, 'device_token_hash' => str_repeat('b', 64)]);
        $url = "/admin/employees/{$employee->id}/devices/{$device->id}/revoke";

        $this->actingAs($hr)->post($url)->assertSessionHasErrors('reason');
        $this->assertNull($device->fresh()->revoked_at);

        $this->actingAs($hr)->post($url, ['reason' => 'Phone lost'])->assertRedirect();

        $this->assertNotNull($device->fresh()->revoked_at);
        $this->assertTrue(AuditLog::where('action', 'device.revoked')->where('reason', 'Phone lost')->exists());
    }

    public function test_device_of_another_employee_cannot_be_revoked_through_the_wrong_url(): void
    {
        $other = $this->user('Employee');
        $device = TrustedDevice::create(['user_id' => $other->id, 'device_token_hash' => str_repeat('c', 64)]);
        $employee = $this->user('Employee');

        $this->actingAs($this->user('HR Admin'))
            ->post("/admin/employees/{$employee->id}/devices/{$device->id}/revoke", ['reason' => 'x'])
            ->assertNotFound();
    }

    public function test_every_role_only_needs_the_minimum_length_password(): void
    {
        $this->setUpFace();
        $super = $this->user('Super Admin');
        $base = ['name' => 'A', 'status' => 'active'];

        // 7 characters: too short, for any role.
        $this->actingAs($super)->post('/admin/employees', $base + ['password' => 'abcdefg', 'email' => 'a@x.test', 'employee_id' => 'A1', 'role' => 'HR Admin', 'face_photo' => $this->selfie()])
            ->assertSessionHasErrors('password');
        // 8 plain lower-case letters: fine, even for an admin role (no 12-character admin rule any more).
        $this->actingAs($super)->post('/admin/employees', $base + ['password' => 'abcdefgh', 'email' => 'b@x.test', 'employee_id' => 'A2', 'role' => 'HR Admin', 'face_photo' => $this->selfie()])
            ->assertSessionHasNoErrors();
    }

    // ---------- schedules ----------

    public function test_schedule_returns_the_period_effective_on_a_date_and_falls_back_to_default(): void
    {
        $night = WorkSchedule::factory()->create(['name' => 'Night', 'start_time' => '22:00', 'end_time' => '06:00']);
        $employee = $this->user('Employee');
        EmployeeSchedule::create(['user_id' => $employee->id, 'work_schedule_id' => $night->id,
            'effective_from' => '2026-12-01', 'effective_to' => '2026-12-31']);

        $this->assertSame('Night', $employee->schedule(Carbon::parse('2026-12-15'))->name);
        $this->assertSame('Office hours', $employee->schedule(Carbon::parse('2027-01-05'))->name);
        $this->assertSame('Office hours', $employee->schedule(Carbon::parse('2026-11-30'))->name);
    }

    public function test_assigning_a_schedule_closes_the_open_period_and_is_audited(): void
    {
        $night = WorkSchedule::factory()->create(['name' => 'Night']);
        $employee = $this->user('Employee');
        $open = EmployeeSchedule::create(['user_id' => $employee->id, 'work_schedule_id' => $this->schedule->id, 'effective_from' => '2026-01-01']);

        $this->actingAs($this->user('HR Admin'))->post("/admin/employees/{$employee->id}/schedules", [
            'work_schedule_id' => $night->id, 'effective_from' => '2026-12-10', 'reason' => 'Moved to night shift',
        ])->assertSessionHasNoErrors();

        $this->assertSame('2026-12-09', $open->fresh()->effective_to->toDateString());
        $this->assertSame('Night', $employee->schedule(Carbon::parse('2026-12-10'))->name);
        $this->assertTrue(AuditLog::where('action', 'employee.schedule_assigned')->exists());
    }

    public function test_work_schedule_changes_are_audited(): void
    {
        $hr = $this->user('HR Admin');
        $data = ['name' => 'Early', 'start_time' => '07:00', 'end_time' => '16:00', 'grace_minutes' => 5, 'working_days' => [1, 2, 3]];

        $this->actingAs($hr)->post('/admin/schedules', $data)->assertSessionHasNoErrors();
        $early = WorkSchedule::where('name', 'Early')->firstOrFail();
        $this->actingAs($hr)->put("/admin/schedules/{$early->id}", ['grace_minutes' => 15, 'reason' => 'Traffic'] + $data);

        $this->assertTrue(AuditLog::where('action', 'schedule.created')->exists());
        $this->assertTrue(AuditLog::where('action', 'schedule.updated')->where('reason', 'Traffic')->exists());
    }

    // ---------- settings ----------

    public function test_settings_change_needs_a_reason_and_records_old_and_new_values(): void
    {
        $super = $this->user('Super Admin');
        $form = [
            'checkout_verification_mode' => 'full', 'checkout_update_window_minutes' => 30, 'min_work_minutes' => 10,
            'max_open_hours' => 20, 'nonce_ttl_minutes' => 2, 'gps_radius_m' => 8, 'gps_max_accuracy_m' => 10, 'gps_max_attempts' => 3, 'face_match_threshold' => 0.5, 'face_min_quality' => 0.5, 'face_max_attempts' => 3, 'liveness_min_score' => 0.7, 'liveness_borderline_margin' => 0.1, 'liveness_challenge' => 'none', 'liveness_duplicate_days' => 30, 'retention_selfie_days' => 90, 'retention_gps_days' => 180, 'retention_attempt_days' => 365, 'retention_attendance_days' => 2555, 'retention_audit_days' => 2555, 'retention_replaced_biometric_days' => 30, 'leaver_biometric_days' => 30,
        ];

        $this->actingAs($super)->put('/admin/settings', $form)->assertSessionHasErrors('reason');
        $this->actingAs($super)->put('/admin/settings', ['gps_radius_m' => -1, 'reason' => 'x'] + $form)->assertSessionHasErrors('gps_radius_m');
        $this->actingAs($super)->put('/admin/settings', $form + ['reason' => 'On-site test'])->assertSessionHasNoErrors();

        $log = AuditLog::where('action', 'settings.updated')->firstOrFail();
        $this->assertEquals(config('attendance.defaults.gps_radius_m'), $log->old_values['gps_radius_m']);
        $this->assertEquals(8, $log->new_values['gps_radius_m']);
        $this->assertSame('On-site test', $log->reason);
    }

    // ---------- holidays ----------

    public function test_holiday_crud_is_audited_and_duplicates_are_rejected(): void
    {
        $hr = $this->user('HR Admin');
        $dept = Department::create(['name' => 'Ops']);

        $this->actingAs($hr)->post('/admin/holidays', ['date' => '2026-12-25', 'name' => 'Christmas'])->assertSessionHasNoErrors();
        $this->actingAs($hr)->post('/admin/holidays', ['date' => '2026-12-25', 'name' => 'Again'])->assertSessionHasErrors('date');
        $this->actingAs($hr)->post('/admin/holidays', ['date' => '2026-12-25', 'name' => 'Ops day', 'department_id' => $dept->id])
            ->assertSessionHasNoErrors();

        $holiday = Holiday::where('name', 'Christmas')->firstOrFail();
        $this->assertSame($hr->id, $holiday->created_by);

        $this->actingAs($hr)->put("/admin/holidays/{$holiday->id}", ['date' => '2026-12-25', 'name' => 'Christmas Day'])->assertSessionHasNoErrors();
        $this->actingAs($hr)->delete("/admin/holidays/{$holiday->id}")->assertSessionHasErrors('reason');
        $this->actingAs($hr)->delete("/admin/holidays/{$holiday->id}", ['reason' => 'Entered twice'])->assertRedirect();

        $this->assertNull($holiday->fresh());
        foreach (['holiday.created', 'holiday.updated', 'holiday.deleted'] as $action) {
            $this->assertTrue(AuditLog::where('action', $action)->exists(), $action);
        }
    }

    // ---------- leaves ----------

    public function test_leave_lifecycle_requires_reasons_and_is_audited(): void
    {
        $hr = $this->user('HR Admin');
        $employee = $this->user('Employee');

        $this->actingAs($hr)->post('/admin/leaves', [
            'user_id' => $employee->id, 'type' => 'annual', 'start_date' => '2026-12-21', 'end_date' => '2026-12-23', 'status' => 'pending',
        ])->assertSessionHasNoErrors();
        $leave = Leave::firstOrFail();

        // Reject needs a reason (R11: approving does not).
        $this->actingAs($hr)->post("/admin/leaves/{$leave->id}/reject")->assertSessionHasErrors('reason');
        $this->assertSame('pending', $leave->fresh()->status);

        $this->actingAs($hr)->post("/admin/leaves/{$leave->id}/approve", ['reason' => 'Manager agreed'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertSame($hr->id, $leave->fresh()->approved_by);

        // approved leave cannot be rejected, only cancelled
        $this->actingAs($hr)->post("/admin/leaves/{$leave->id}/reject", ['reason' => 'x'])->assertSessionHasErrors('reason');
        $this->actingAs($hr)->post("/admin/leaves/{$leave->id}/cancel", ['reason' => 'Plans changed'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $leave->fresh()->status);

        $this->assertTrue(AuditLog::where('action', 'leave.created')->exists());
        $this->assertTrue(AuditLog::where('action', 'leave.approved')->where('reason', 'Manager agreed')->exists());
        $this->assertTrue(AuditLog::where('action', 'leave.cancelled')->where('reason', 'Plans changed')->exists());
    }

    public function test_leave_end_date_cannot_be_before_start_date(): void
    {
        $this->actingAs($this->user('HR Admin'))->post('/admin/leaves', [
            'user_id' => $this->user('Employee')->id, 'type' => 'sick', 'start_date' => '2026-12-10', 'end_date' => '2026-12-09', 'status' => 'approved',
        ])->assertSessionHasErrors('end_date');
    }

    // ---------- audit log ----------

    public function test_audit_log_viewer_filters_by_action_and_logs_the_view(): void
    {
        AuditLog::create(['action' => 'leave.approved', 'created_at' => now()]);
        AuditLog::create(['action' => 'holiday.created', 'created_at' => now()]);

        $this->actingAs($this->user('Super Admin'))->get('/admin/logs/audit?q=leave')
            ->assertOk()->assertSee('leave.approved')->assertDontSee('holiday.created');
        $this->actingAs($this->user('Super Admin'))->get('/admin/audit-logs')->assertRedirect('/admin/logs/audit');

        $this->assertTrue(AccessLog::where('resource_type', 'log')->where('action', 'viewed:audit')->exists());
    }

    public function test_access_logs_cannot_be_changed_or_deleted(): void
    {
        $log = AccessLog::create(['resource_type' => 'x', 'action' => 'viewed', 'created_at' => now()]);

        try {
            $log->update(['action' => 'tampered']);
            $this->fail('Update should be blocked');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $log->delete();
    }

    // ---------- CSV import ----------

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('employees.csv', $content);
    }

    public function test_csv_import_previews_without_saving_then_creates_valid_rows(): void
    {
        Department::create(['name' => 'Sales']);
        $hr = $this->user('HR Admin');
        $csv = "employee_id,name,email,role,department,position\n"
            ."E200,Aina,aina@x.test,Employee,Sales,Clerk\n"
            ."E201,Ben,ben@x.test,Management,,\n";

        $this->actingAs($hr)->post('/admin/employees/import/preview', ['file' => $this->csv($csv)])
            ->assertOk()->assertSee('2 of 2 rows are valid');
        $this->assertFalse(User::where('employee_id', 'E200')->exists());

        $this->actingAs($hr)->post('/admin/employees/import')->assertRedirect('/admin/employees');

        $aina = User::where('employee_id', 'E200')->firstOrFail();
        $this->assertSame('Sales', $aina->department->name);
        $this->assertTrue($aina->hasRole('Employee'));
        $this->assertTrue(User::where('employee_id', 'E201')->firstOrFail()->hasRole('Management'));
        $this->assertSame(2, AuditLog::where('action', 'employee.created')->where('reason', 'CSV import')->count());
    }

    public function test_csv_import_rejects_duplicate_employee_ids_in_file_and_database(): void
    {
        $hr = $this->user('HR Admin');
        User::factory()->create(['employee_id' => 'E300']);
        $csv = "employee_id,name,email,role\n"
            ."E300,Exists,exists@x.test,Employee\n"
            ."E301,First,first@x.test,Employee\n"
            ."E301,Second,second@x.test,Employee\n";

        $this->actingAs($hr)->post('/admin/employees/import/preview', ['file' => $this->csv($csv)])
            ->assertSee('Employee ID already exists.')
            ->assertSee('Employee ID repeated in the file (line 3).')
            ->assertSee('1 of 3 rows are valid');

        $this->actingAs($hr)->post('/admin/employees/import');

        $this->assertSame(1, User::where('employee_id', 'E301')->count());
        $this->assertSame('First', User::where('employee_id', 'E301')->first()->name);
    }

    public function test_csv_import_rejects_invalid_roles_and_hr_cannot_import_super_admins(): void
    {
        $hr = $this->user('HR Admin');
        $csv = "employee_id,name,email,role\n"
            ."E400,Boss,boss@x.test,Super Admin\n"
            ."E401,Typo,typo@x.test,Employe\n";

        $this->actingAs($hr)->post('/admin/employees/import/preview', ['file' => $this->csv($csv)])
            ->assertSee('Role must be one of')
            ->assertSee('0 of 2 rows are valid');

        $this->actingAs($hr)->post('/admin/employees/import');
        $this->assertFalse(User::whereIn('employee_id', ['E400', 'E401'])->exists());
    }

    public function test_csv_import_rejects_a_file_without_the_required_header(): void
    {
        $this->actingAs($this->user('HR Admin'))
            ->post('/admin/employees/import/preview', ['file' => $this->csv("id,full_name\n1,X\n")])
            ->assertSessionHasErrors('file');
    }

    // ---------- security ----------

    public function test_account_is_locked_after_repeated_failures_from_different_ips(): void
    {
        $user = $this->user('Employee');

        foreach (range(1, config('attendance.security.lockout_attempts')) as $i) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.$i"])
                ->post('/login', ['email' => $user->email, 'password' => 'wrong']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_security_headers_are_set(): void
    {
        $this->get('/login')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Content-Security-Policy');
    }

    public function test_csp_uses_a_nonce_and_can_be_switched_to_report_only(): void
    {
        config(['attendance.security.csp_mode' => 'enforce']);
        $response = $this->get('/login');
        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[A-Za-z0-9]+' 'unsafe-eval' 'wasm-unsafe-eval';/", $policy);
        $this->assertStringNotContainsString('unsafe-inline', explode(';', explode('script-src', $policy)[1])[0]); // scripts: nonce only
        preg_match("/'nonce-([A-Za-z0-9]+)'/", $policy, $m);
        $this->assertStringContainsString('nonce="'.$m[1].'"', (string) $response->getContent()); // @vite tags carry it
        $this->assertNull($response->headers->get('Content-Security-Policy-Report-Only'));

        config(['attendance.security.csp_mode' => 'report']); // the kill switch
        $this->get('/login')->assertHeader('Content-Security-Policy-Report-Only')->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_public_registration_is_closed(): void
    {
        $this->get('/register')->assertNotFound();
    }
}
