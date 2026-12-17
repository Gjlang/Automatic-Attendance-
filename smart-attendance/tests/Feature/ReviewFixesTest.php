<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Leave;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\LeaveUpdate;
use App\Notifications\LoanUpdate;
use App\Services\AttendanceService;
use App\Services\LoanService;
use Database\Seeders\AssetSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** R13 review fixes: nobody decides their own, loan returns need an approver, working days only, sign-in limit. Today: Wed 2026-12-09. */
class ReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, AssetSeeder::class]);
        WorkSchedule::create(['name' => 'Office', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-09 10:00:00');
        Notification::fake();
        Setting::put('loan_email_approval_enabled', true);
        $this->hr = User::factory()->create(['email' => 'hr@bluedale.test'])->assignRole('HR Admin');
        $this->staff = User::factory()->create()->assignRole('Employee');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function loan(User $user, string $from, string $to, string $requestStatus = 'approved', string $status = 'approved'): Loan
    {
        $request = LoanRequest::create(['user_id' => $user->id, 'status' => $requestStatus]);

        return $request->loans()->create(['asset_id' => Asset::where('code', 'L01')->value('id'), 'user_id' => $user->id,
            'date_out' => $from, 'expected_return' => $to, 'status' => $status]);
    }

    public function test_an_approver_cannot_decide_their_own_borrow_request_in_the_app_or_by_email(): void
    {
        $other = User::factory()->create()->assignRole('HR Admin');
        $loans = app(LoanService::class);
        $this->assertArrayNotHasKey('hr@bluedale.test', $loans->approvalMailTo($this->hr)); // not emailed about their own request

        $own = $this->loan($this->hr, '2026-12-10', '2026-12-11', 'pending', 'pending')->loanRequest;
        $this->actingAs($this->hr)->post(route('admin.loan-requests.approve', $own))->assertSessionHasErrors('request');

        $link = URL::temporarySignedRoute('loan-requests.email-decision', now()->addDay(), ['loanRequest' => $own->id, 'email' => 'hr@bluedale.test'], absolute: false);
        $this->flushSession();
        $this->post($link, ['decision' => 'approve'])->assertSessionHasErrors('request');
        $this->assertSame('pending', $own->fresh()->status);

        $this->flushSession();
        $this->actingAs($other)->post(route('admin.loan-requests.approve', $own))->assertSessionHasNoErrors();
        $this->assertSame('approved', $own->fresh()->status);
    }

    public function test_hr_cannot_record_or_correct_their_own_leave_or_attendance(): void
    {
        $this->actingAs($this->hr)->post('/admin/leaves', ['user_id' => $this->hr->id, 'type' => 'annual',
            'start_date' => '2026-12-14', 'end_date' => '2026-12-14', 'status' => 'approved'])->assertSessionHasErrors('user_id');
        $this->actingAs($this->hr)->post('/admin/attendance/status', ['user_id' => $this->hr->id, 'work_date' => '2026-12-08',
            'status' => 'present', 'reason' => 'was in'])->assertSessionHasErrors('reason');
        $this->actingAs($this->hr)->post('/admin/corrections/absence', ['user_id' => $this->hr->id, 'work_date' => '2026-12-08',
            'reason' => 'away'])->assertSessionHasErrors('user_id');
        $this->assertSame(0, Leave::count());

        // Someone else's: still fine.
        $this->actingAs($this->hr)->post('/admin/leaves', ['user_id' => $this->staff->id, 'type' => 'annual',
            'start_date' => '2026-12-14', 'end_date' => '2026-12-14', 'status' => 'approved'])->assertSessionHasNoErrors();
    }

    public function test_a_reported_return_waits_for_an_approver_who_can_confirm_from_the_email(): void
    {
        $loan = $this->loan($this->staff, '2026-12-01', '2026-12-08');
        $this->actingAs($this->staff)->post(route('loans.return', $loan))->assertSessionHasNoErrors();
        $this->assertSame('approved', $loan->fresh()->status); // still on loan for stock and the dashboard

        $sent = null;
        Notification::assertSentTo($this->hr, LoanUpdate::class, function ($n) use (&$sent) {
            return $n->kind === 'return_requested' && ($sent = $n);
        });
        $this->assertStringContainsString('/email-return?email=hr%40bluedale.test', (string) $sent->toMail($this->hr)->render());

        // The borrower's own address can never confirm.
        $mine = URL::temporarySignedRoute('loans.email-return', now()->addDay(), ['loan' => $loan->id, 'email' => strtolower($this->staff->email)], absolute: false);
        $this->flushSession();
        $this->get($mine)->assertForbidden(); // not on the approval list

        $link = URL::temporarySignedRoute('loans.email-return', now()->addDay(), ['loan' => $loan->id, 'email' => 'hr@bluedale.test'], absolute: false);
        $this->get($link)->assertOk()->assertSee('Yes, the item is back');
        $this->post($link, ['decision' => 'confirm'])->assertSessionHasNoErrors();
        $this->assertSame('returned', $loan->fresh()->status);
        $this->assertSame('2026-12-09', $loan->fresh()->returned_on->toDateString());
    }

    public function test_an_approver_can_decline_a_reported_return(): void
    {
        $loan = $this->loan($this->staff, '2026-12-01', '2026-12-08');
        app(LoanService::class)->requestReturn($loan);

        $this->actingAs($this->hr)->post(route('admin.loans.return-decline', $loan))->assertSessionHasNoErrors();
        $this->assertSame('approved', $loan->fresh()->status);
        $this->assertNull($loan->fresh()->returned_on);
        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'return_declined');
    }

    public function test_leave_counts_working_days_only_in_the_email_and_attendance(): void
    {
        // Friday 11 to Tuesday 15 December: Sat + Sun are not leave days.
        $leave = Leave::create(['user_id' => $this->staff->id, 'type' => 'annual', 'start_date' => '2026-12-11',
            'end_date' => '2026-12-15', 'status' => 'approved', 'days' => 3]);

        $html = (string) (new LeaveUpdate('decided', $leave))->toMail($this->staff)->render();
        $this->assertStringContainsString('3 working day(s)', $html);

        $month = app(AttendanceService::class)->monthSummary($this->staff, Carbon::parse('2026-12-01'));
        $this->assertSame('on_leave', $month['dates']['2026-12-11']['status']);
        $this->assertNotSame('on_leave', $month['dates']['2026-12-12']['status']);
        $this->assertNotSame('on_leave', $month['dates']['2026-12-13']['status']);
        $this->assertSame(3, $month['totals']['on_leave']);
    }

    public function test_sop_videos_have_their_own_page_for_signed_in_staff_only(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('sop/sop-1.mp4', str_repeat('v', 2000));
        Setting::put('leave_requests_enabled', true);

        $this->get('/sop')->assertRedirect(route('login'));
        $this->get('/sop-videos/1')->assertRedirect(route('login'));
        $this->actingAs($this->staff)->get('/dashboard')->assertOk()->assertSee(route('sop.index'));
        // The R13 file is adopted as a video record on first view; sop-2.mp4 was never uploaded, so it is not listed.
        $this->actingAs($this->staff)->get('/sop')->assertOk()->assertSee('SOP videos')->assertSee('SOP video 1')->assertDontSee('SOP video 2');
        $video = \App\Models\SopVideo::sole();
        $this->actingAs($this->staff)->get('/my-leave')->assertOk()->assertDontSee(route('sop.video', $video))->assertSee(route('sop.index'));
        $this->get(route('sop.video', $video))->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->withHeader('Range', 'bytes=0-99')->get(route('sop.video', $video))->assertStatus(206); // phones seek
        Storage::disk('local')->delete('sop/sop-1.mp4');
        $this->get(route('sop.video', $video))->assertNotFound(); // missing file: 404, and the page simply leaves it out
        $this->get('/sop')->assertOk()->assertSee('No SOP videos yet.');
        $this->get('/sop-videos/..%2F.env')->assertNotFound();
    }

    public function test_everyone_signs_in_again_after_the_sign_in_limit(): void
    {
        config(['attendance.security.session_max_hours' => 12]);
        $this->actingAs($this->staff)->get('/my-attendance')->assertOk();

        Carbon::setTestNow('2026-12-09 23:00:00');
        $this->get('/my-attendance')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_remember_me_is_for_employees_only_and_lasts_30_days(): void
    {
        config(['attendance.security.session_max_hours' => 12, 'attendance.security.admin_idle_minutes' => 30]);
        $this->get('/login')->assertSee('name="remember"', false)->assertSee('checked', false); // ticked by default
        $recaller = \Illuminate\Support\Facades\Auth::guard('web')->getRecallerName();
        $employee = User::factory()->create(['password' => bcrypt('Secret-pass-123')])->assignRole('Employee');

        // Employee, ticked: a 30-day cookie, no 12-hour limit.
        $response = $this->post('/login', ['email' => $employee->email, 'password' => 'Secret-pass-123', 'remember' => '1']);
        $response->assertRedirect()->assertCookie($recaller);
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === $recaller);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $cookie->getExpiresTime(), 60);
        Carbon::setTestNow(now()->addDays(3));
        $this->get('/my-attendance')->assertOk();
        $this->assertAuthenticatedAs($employee);
        $this->post('/logout');
        $this->assertGuest();

        // Employee, unticked (shared phone): the 12-hour limit stays.
        $this->post('/login', ['email' => $employee->email, 'password' => 'Secret-pass-123'])->assertRedirect()->assertCookieMissing($recaller);
        $this->get('/my-attendance')->assertOk(); // the page after signing in starts the clock
        Carbon::setTestNow(now()->addHours(13));
        $this->get('/my-attendance')->assertRedirect(route('login'));
        $this->assertGuest();

        // HR Admin and Super Admin (even with the Employee role too), ticked: no cookie, the 12-hour limit and idle logout stay.
        foreach (['HR Admin', 'Super Admin'] as $role) {
            $admin = User::factory()->create(['password' => bcrypt('Secret-pass-123')])->assignRole([$role, 'Employee']);
            $this->post('/login', ['email' => $admin->email, 'password' => 'Secret-pass-123', 'remember' => '1'])
                ->assertRedirect()->assertCookieMissing($recaller);
            $this->get('/my-attendance')->assertOk();
            Carbon::setTestNow(now()->addMinutes(31));
            $this->get('/my-attendance')->assertRedirect(route('login'));
            $this->assertGuest();
        }
    }
}
