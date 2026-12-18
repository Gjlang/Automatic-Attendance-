<?php

namespace Tests\Feature;

use App\Mail\LeaveApprovalMail;
use App\Models\AttendanceDay;
use App\Models\Leave;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** R23: leaving before the end of the working hours needs Emergency Leave approved by HOD, then Management. */
class R23EmergencyLeaveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-09 14:30:00');
        Storage::fake('local');
        Notification::fake();
        Mail::fake();
        Setting::put('leave_requests_enabled', true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function link(string $email, string $step): string
    {
        return Mail::queued(LeaveApprovalMail::class, fn ($m) => $m->hasTo($email) && $m->step === $step && ! $m->info)->last()->url;
    }

    public function test_emergency_leave_button_form_hod_then_management_then_check_out(): void
    {
        $gilang = User::factory()->create(['name' => 'Gilang', 'employee_id' => 'GV', 'annual_leave_days' => 14])->assignRole('Employee');
        AttendanceDay::create(['user_id' => $gilang->id, 'work_date' => '2026-12-09', 'status' => 'open', 'day_status' => 'present',
            'opened_at' => '2026-12-09 08:50:00', 'expected_end_at' => '2026-12-09 18:00:00']);
        $state = fn () => app(AttendanceService::class)->state($gilang->fresh());
        $this->assertTrue($state()['too_early']);

        // The button leads to My leave with Emergency Leave for today filled in (document may follow).
        $this->actingAs($gilang)->get(route('leaves.mine', ['emergency' => 1]))->assertOk()
            ->assertSee('data-testid="emergency-banner"', false)->assertSee('value="2026-12-09"', false);
        $this->actingAs($gilang)->post('/my-leave', ['type' => 'emergency', 'start_date' => '2026-12-09', 'end_date' => '2026-12-09',
            'note' => 'Child sick at school', 'company' => config('attendance.leave.companies')[0], 'signature' => LeaveAndShiftsTest::SIGNATURE])
            ->assertSessionHasNoErrors();
        $leave = Leave::sole();
        $this->assertSame(['emergency', 'pending', 1.0], [$leave->type, $leave->status, (float) $leave->days]);
        $this->assertTrue($state()['too_early']); // waiting: still locked
        // Emails name the employee "ID - Name", subject and text.
        $hodMail = Mail::queued(LeaveApprovalMail::class, fn ($m) => $m->hasTo('chang@bluedale.com.my'))->first();
        $this->assertSame('HOD APPROVAL - GV - Gilang', $hodMail->envelope()->subject);
        $this->assertStringContainsString('GV - Gilang asked for leave', $hodMail->render());
        $this->assertStringNotContainsString('Gilang (GV)', $hodMail->render());

        // HOD approves by email: still locked (Management next).
        $this->post($this->link('chang@bluedale.com.my', 'hod'), ['decision' => 'approve', 'sign' => LeaveAndShiftsTest::SIGNATURE]);
        $this->assertSame('pending', $leave->fresh()->status);
        $this->assertTrue($state()['too_early']);

        // Management approves: check-out opens before 18:00.
        $this->post($this->link('annie@bluedale.com.my', 'management'), ['decision' => 'approve', 'sign' => LeaveAndShiftsTest::SIGNATURE]);
        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertFalse($state()['too_early']);
        auth()->logout();
        $this->actingAs($gilang)->get('/attendance')->assertDontSee('data-testid="checkout-locked"', false);
    }

    public function test_emergency_leave_for_another_day_still_needs_its_document(): void
    {
        $u = User::factory()->create(['annual_leave_days' => 14])->assignRole('Employee');
        $this->actingAs($u)->post('/my-leave', ['type' => 'emergency', 'start_date' => '2026-12-10', 'end_date' => '2026-12-10',
            'note' => 'x', 'company' => config('attendance.leave.companies')[0], 'signature' => LeaveAndShiftsTest::SIGNATURE])
            ->assertSessionHasErrors('proofs');
    }
}
