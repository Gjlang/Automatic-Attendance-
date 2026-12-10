<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\AppealDecided;
use App\Notifications\LeaveUpdate;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithFace;
use Tests\Concerns\InteractsWithGps;
use Tests\TestCase;

/** Grouped admin menu, staff bottom bar, today card, notification inbox and the one-button check-in page. */
class NavigationAndCheckInUxTest extends TestCase
{
    use InteractsWithFace, InteractsWithGps, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->setUpOffice();
        $this->setUpFace();
        WorkSchedule::create(['name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-02 08:55:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(): User
    {
        return $this->registerFace(User::factory()->create(['name' => 'Test Worker'])->assignRole('Employee'), 640);
    }

    private function notifyRow(User $user, string $type, array $data): void
    {
        $user->notifications()->create(['id' => (string) Str::uuid(), 'type' => $type, 'data' => $data]);
    }

    public function test_staff_get_today_card_bottom_bar_and_no_admin_menu(): void
    {
        $this->actingAs($this->employee())->get('/dashboard')->assertOk()
            ->assertSee('data-testid="today-card"', false)->assertSee('Not checked in yet')
            ->assertSee('data-testid="bottom-bar"', false)->assertSee('data-testid="notification-bell"', false)
            ->assertDontSee(route('admin.employees.index'))->assertDontSee(route('admin.settings.edit'));
    }

    public function test_admin_menu_groups_link_every_section(): void
    {
        $hr = User::factory()->create()->assignRole('HR Admin');
        $this->actingAs($hr)->get('/admin/review')->assertOk()
            ->assertSee(route('admin.employees.index'))->assertSee(route('admin.settings.edit'))
            ->assertSee(route('admin.payroll.index'))->assertSee(route('admin.logs.index'));
    }

    public function test_inbox_lists_all_kinds_and_corrections_page_only_reads_its_own(): void
    {
        $user = $this->employee();
        $this->notifyRow($user, LeaveUpdate::class, ['kind' => 'leave_approved', 'message' => 'Leave approved', 'leave_id' => 1]);
        $this->notifyRow($user, AppealDecided::class, ['kind' => 'appeal', 'correction_request_id' => 1, 'work_date' => '2026-12-01',
            'scan' => 'check-in', 'time' => '08:50', 'status' => 'approved', 'decision_reason' => 'Photos match']);

        $this->actingAs($user)->get('/dashboard')->assertSee('new')->assertSee('2 unread');

        // Corrections marks the appeal read, the leave update stays unread for the inbox.
        $this->actingAs($user)->get('/corrections')->assertOk();
        $this->assertSame([LeaveUpdate::class], $user->unreadNotifications()->pluck('type')->all());

        $this->actingAs($user)->get('/notifications')->assertOk()
            ->assertSee('Leave approved')->assertSee('Your appeal for the check-in at 08:50 on 2026-12-01 was approved.')
            ->assertSee(route('leaves.form', 1)); // opens that exact form
        $this->assertSame(0, $user->unreadNotifications()->count());
    }

    public function test_employee_list_filters_sorts_exports_and_deactivates_inline(): void
    {
        $hr = User::factory()->create(['name' => 'Hana HR'])->assignRole('HR Admin');
        $ops = \App\Models\Department::create(['name' => 'Ops']);
        $zed = User::factory()->create(['name' => 'Zed', 'employee_id' => 'E-2', 'department_id' => $ops->id])->assignRole('Employee');
        User::factory()->create(['name' => 'Amy', 'employee_id' => 'E-1', 'status' => 'inactive'])->assignRole('Employee');

        $this->actingAs($hr)->get('/admin/employees?department_id='.$ops->id)->assertOk()->assertSee('Zed')->assertDontSee('Amy');
        $this->actingAs($hr)->get('/admin/employees?status=inactive')->assertOk()->assertSee('Amy')->assertDontSee('Zed');
        $this->actingAs($hr)->get('/admin/employees?role=Employee&sort=name&dir=desc')->assertOk()->assertSeeInOrder(['Zed', 'Amy']);
        $this->actingAs($hr)->get('/admin/employees?role=NoSuchRole')->assertSessionHasErrors('role');
        $this->actingAs($hr)->get('/admin/employees')->assertSee(route('admin.employees.attendance', $zed));

        $csv = $this->actingAs($hr)->get('/admin/employees/export?status=active&role=Employee')->assertOk()->streamedContent();
        $this->assertStringContainsString('E-2,Zed', $csv);
        $this->assertStringNotContainsString('Amy', $csv);

        // Deactivate needs a reason; never yourself.
        $this->actingAs($hr)->post(route('admin.employees.status', $zed), ['status' => 'inactive'])->assertSessionHasErrors('reason');
        $this->actingAs($hr)->post(route('admin.employees.status', $zed), ['status' => 'inactive', 'reason' => 'Left the company'])->assertSessionHasNoErrors();
        $this->assertSame('inactive', $zed->fresh()->status);
        $this->assertNotNull($zed->fresh()->biometric_delete_after); // same face-data timer as the edit form
        $this->actingAs($hr)->post(route('admin.employees.status', $hr), ['status' => 'inactive', 'reason' => 'oops'])->assertForbidden();
    }

    public function test_setup_checklist_shows_only_open_steps_to_settings_admins(): void
    {
        WorkSchedule::query()->delete();
        $hr = User::factory()->create()->assignRole('HR Admin');
        $this->actingAs($hr)->get('/dashboard')->assertSee('data-testid="setup-checklist"', false)->assertSee('Create a work schedule');
        $this->actingAs($this->employee())->get('/dashboard')->assertDontSee('data-testid="setup-checklist"', false);
    }

    public function test_status_codes_read_as_words(): void
    {
        $this->assertSame('Pending verification', \App\Support\Status::label('pending_verification'));
        $this->assertSame('Present (late)', \App\Support\Status::label('present_late'));
        $this->assertSame('-', \App\Support\Status::label(null));
        $this->assertStringContainsString('bg-red', \App\Support\Status::classes('rejected_face_mismatch'));
        $this->assertSame('02 Dec 2026 08:55', now()->uiDateTime());
    }

    public function test_check_in_page_has_one_button_steps_and_configured_timezone(): void
    {
        $this->actingAs($this->employee())->get('/attendance')->assertOk()
            ->assertSee('data-testid="scan-steps"', false)
            ->assertSee('Kuala Lumpur time')->assertDontSee('Malaysia time')
            ->assertDontSee('Update check-out');
    }
}
