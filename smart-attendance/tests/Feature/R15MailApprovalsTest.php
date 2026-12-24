<?php

namespace Tests\Feature;

use App\Mail\LeaveApprovalMail;
use App\Mail\LeaveMonitorMail;
use App\Models\AuditLog;
use App\Models\Leave;
use App\Models\LeaveApprovalToken;
use App\Models\MailDelivery;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\LeaveUpdate;
use App\Services\LeaveApprovalService;
use App\Services\LoanService;
use App\Services\ScheduledReportService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * R15: report emails one per recipient with a delivery log; two-step leave approval by email (HOD, then Management)
 * with single-use signed links. "Today" is Wed 2026-12-09 15:00; the leave asked for is Mon 14 - Fri 18 Dec.
 */
class R15MailApprovalsTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNATURE = LeaveAndShiftsTest::SIGNATURE;

    private User $super;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-09 15:00:00');
        Storage::fake('local');
        Notification::fake();
        Setting::put('leave_requests_enabled', true);
        $this->super = User::factory()->create(['name' => 'Annie', 'email' => 'annie@bluedale.com.my'])->assignRole('Super Admin');
        $this->hr = User::factory()->create(['name' => 'Hr Person', 'email' => 'hr@example.com'])->assignRole('HR Admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(string $name, array $attrs = []): User
    {
        return User::factory()->create($attrs + ['name' => $name, 'annual_leave_days' => 14, 'position' => 'Designer'])->assignRole('Employee');
    }

    private function ask(User $u, string $type = 'annual'): Leave
    {
        $this->actingAs($u)->post('/my-leave', ['type' => $type, 'start_date' => '2026-12-14', 'end_date' => '2026-12-18', 'note' => 'Family trip',
            'company' => 'Bluedale Media (M) Sdn. Bhd.', 'signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        auth()->logout();

        return Leave::latest('id')->firstOrFail();
    }

    /** The "Review and sign" link queued for $email at $step (the latest one). */
    private function link(string $email, string $step = 'hod'): string
    {
        $mail = Mail::queued(LeaveApprovalMail::class, fn ($m) => $m->hasTo($email) && $m->step === $step && ! $m->info)->last();
        $this->assertNotNull($mail, "no {$step} email to {$email}");

        return $mail->url;
    }

    private function sent(string $step): array
    {
        return Mail::queued(LeaveApprovalMail::class, fn ($m) => $m->step === $step && ! $m->info)->map(fn ($m) => $m->to[0]['address'])->values()->all();
    }

    // ---------- Task 2: two-step approval ----------

    public function test_hod_then_management_approve_by_email_and_the_employee_gets_the_pdf(): void
    {
        Mail::fake();
        $bala = $this->employee('Bala');
        $leave = $this->ask($bala);

        $this->assertSame(['media3@bluedale.com.my', 'chang@bluedale.com.my'], $this->sent('hod'));
        $this->assertSame('HOD APPROVAL - Bala', (new LeaveApprovalMail($leave->id, 'hod', 'https://x.test'))->envelope()->subject); // + "ID - Name" (no ID: the name)
        $this->assertSame(2, MailDelivery::where('kind', 'leave_hod')->where('ref_id', $leave->id)->count());

        // The page: summary, no menu / no link into the app. Approve needs a signature.
        $chang = $this->link('chang@bluedale.com.my');
        $this->assertStringNotContainsString('chang', strtolower(parse_url($chang, PHP_URL_PATH).parse_url($chang, PHP_URL_QUERY))); // no personal data in the URL
        $page = $this->get($chang)->assertOk()->assertSee('Family trip')->assertSee('Bala')->assertSee('data-leave-sign', false);
        $page->assertDontSee(route('dashboard'))->assertHeader('Cache-Control', 'no-store, private');
        $this->post($chang, ['decision' => 'approve'])->assertSessionHasErrors('signature');
        $this->post($chang, ['decision' => 'approve', 'sign' => self::SIGNATURE, 'comment' => 'OK from HOD'])->assertSessionHas('leave_approval_done');

        $leave->refresh();
        $this->assertSame('pending', $leave->status);
        $this->assertSame(['approved', 'chang@bluedale.com.my'], [$leave->hod_decision, $leave->hod_email]);
        Storage::disk('local')->assertExists($leave->hod_signature);
        // The other HOD's link now says it was decided; nothing changes.
        $this->get($this->link('media3@bluedale.com.my'))->assertOk()->assertSee('Already decided: approved by chang@bluedale.com.my');
        $this->post($this->link('media3@bluedale.com.my'), ['decision' => 'reject', 'comment' => 'No'])->assertSessionHasErrors('decision');

        // Step 2 to management (the gmail, Annie, Lyndon), with the HOD's name, time and signature (R27: they also had a link at the HOD step).
        $this->assertSame([...['gilangeko70@gmail.com', 'annie@bluedale.com.my', 'lyndon@bluedale.com.my'], ...['gilangeko70@gmail.com', 'annie@bluedale.com.my', 'lyndon@bluedale.com.my']], $this->sent('management'));
        $mgmtMail = new LeaveApprovalMail($leave->id, 'management', 'https://x.test/review');
        $this->assertSame('MANAGEMENT APPROVAL - Bala', $mgmtMail->envelope()->subject);
        $html = $mgmtMail->render();
        $this->assertStringContainsString('HOD approved:', $html);
        $this->assertStringContainsString('Review and sign', $html);
        $this->get($this->link('lyndon@bluedale.com.my', 'management'))->assertSee('HOD approved:')->assertSee('data:image/png;base64', false);

        $this->post($this->link('lyndon@bluedale.com.my', 'management'), ['decision' => 'approve', 'sign' => self::SIGNATURE])->assertSessionHas('leave_approval_done');
        $leave->refresh();
        $this->assertSame(['approved', 'approved'], [$leave->status, $leave->mgmt_decision]);
        $this->get($this->link('annie@bluedale.com.my', 'management'))->assertSee('Already decided');
        Notification::assertSentTo($bala, LeaveUpdate::class, fn ($n) => $n->kind === 'decided');
        $this->assertSame(['leave.hod_approved', 'leave.management_approved'],
            AuditLog::whereIn('action', ['leave.hod_approved', 'leave.management_approved'])->orderBy('id')->pluck('action')->all());
        $this->assertSame('OK from HOD', AuditLog::where('action', 'leave.hod_approved')->sole()->reason);

        // Confirmation email carries the leave form PDF; the form shows both signed boxes and the timeline.
        $mail = (new LeaveUpdate('decided', $leave))->toMail($bala);
        $this->assertCount(1, $mail->rawAttachments);
        $this->assertStringStartsWith('%PDF', $mail->rawAttachments[0]['data']);
        $form = $this->actingAs($this->hr)->get(route('leaves.form', $leave))->assertOk();
        $form->assertSee('data-testid="hod-box"', false)->assertSee('data-testid="management-box"', false)
            ->assertSee(route('leaves.signature', [$leave, 'hod']))->assertSee(route('leaves.signature', [$leave, 'management']))
            ->assertSee('Approved by chang@bluedale.com.my')->assertSee('Approved by lyndon@bluedale.com.my');
        $this->get(route('leaves.signature', [$leave, 'hod']))->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_links_are_hashed_single_use_expire_after_two_days_and_reject_needs_a_reason(): void
    {
        Mail::fake();
        $bala = $this->employee('Bala');
        $leave = $this->ask($bala);
        $url = $this->link('media3@bluedale.com.my');
        $raw = basename(parse_url($url, PHP_URL_PATH));

        $this->assertSame(0, LeaveApprovalToken::where('token_hash', $raw)->count()); // only the hash is stored
        $this->assertSame(1, LeaveApprovalToken::where('token_hash', hash('sha256', $raw))->count());
        $this->get(str_replace('signature=', 'signature=0', $url))->assertSee('not valid or has expired'); // tampered

        $this->post($url, ['decision' => 'reject', 'comment' => ' '])->assertSessionHasErrors('comment');
        $this->post($url, ['decision' => 'reject', 'comment' => 'Busy week'])->assertSessionHas('leave_approval_done');
        $leave->refresh();
        $this->assertSame(['rejected', 'Busy week', 'rejected'], [$leave->status, $leave->decision_reason, $leave->hod_decision]);
        $this->assertSame(0, LeaveApprovalToken::where(['leave_id' => $leave->id, 'step' => 'management'])->count()); // a HOD rejection ends it
        Notification::assertSentTo($bala, LeaveUpdate::class, fn ($n) => $n->kind === 'decided');
        // Used: the redirect shows the thank-you once; later visits say it was used, and a second press changes nothing.
        $this->get($url)->assertSee('Rejected. The employee gets an email with your reason.');
        $this->get($url)->assertSee('You already rejected this request');
        $this->post($url, ['decision' => 'approve', 'sign' => self::SIGNATURE])->assertSessionHasErrors('decision');

        // Expiry: a second request's link stops working after 2 days.
        $other = $this->employee('Chen');
        $this->ask($other);
        $late = $this->link('chang@bluedale.com.my');
        Carbon::setTestNow(now()->addDays(2)->addMinute());
        $this->get($late)->assertSee('not valid or has expired');
        $this->post($late, ['decision' => 'approve', 'sign' => self::SIGNATURE]);
        $this->assertNull(Leave::where('user_id', $other->id)->sole()->hod_decided_at);
    }

    public function test_nobody_gets_or_approves_their_own_request(): void
    {
        Mail::fake();
        $chang = $this->employee('Chang', ['email' => 'chang@bluedale.com.my']);
        $leave = $this->ask($chang);
        $this->assertSame(['media3@bluedale.com.my'], $this->sent('hod'));

        // A forged link for the applicant is refused.
        LeaveApprovalToken::create(['leave_id' => $leave->id, 'step' => 'hod', 'email' => 'chang@bluedale.com.my',
            'token_hash' => hash('sha256', 'x'), 'expires_at' => now()->addDay()]);
        $this->assertSame('Nobody can approve their own request.', app(LeaveApprovalService::class)->problem(LeaveApprovalToken::latest('id')->first()));

        // Lyndon (management) applies: management step skips him, and the HOD who approved is skipped there too.
        Setting::put('leave_management_emails', 'lyndon@bluedale.com.my, media3@bluedale.com.my, annie@bluedale.com.my');
        $lyndon = $this->employee('Lyndon', ['email' => 'lyndon@bluedale.com.my']);
        $this->ask($lyndon, 'unpaid'); // owners have no annual leave entitlement
        $lyndonLeave = Leave::where('user_id', $lyndon->id)->sole();
        $hodLink = Mail::queued(LeaveApprovalMail::class, fn ($m) => $m->leaveId === $lyndonLeave->id && $m->hasTo('media3@bluedale.com.my'))->last()->url;
        $this->assertSame(['annie@bluedale.com.my'], Mail::queued(LeaveApprovalMail::class, fn ($m) => $m->leaveId === $lyndonLeave->id && $m->step === 'management')
            ->map(fn ($m) => $m->to[0]['address'])->values()->all()); // never Lyndon himself; media3 already has its HOD link
        // R27: media3 is also on the Management list, so its approval is final.
        $this->post($hodLink, ['decision' => 'approve', 'sign' => self::SIGNATURE])->assertSessionHas('leave_approval_done');
        $this->assertSame(['approved', 'approved'], [$lyndonLeave->fresh()->status, $lyndonLeave->fresh()->mgmt_decision]);

        // HR cannot resend for their own leave either.
        $this->actingAs($this->hr)->post(route('admin.leaves.resend-approval', $leave), [])->assertSessionHasErrors('reason');
    }

    public function test_reminder_once_after_24_hours_and_hr_resend_with_reason(): void
    {
        Mail::fake();
        $leave = $this->ask($this->employee('Bala'));
        $first = $this->link('media3@bluedale.com.my');

        Carbon::setTestNow(now()->addHours(23));
        $this->artisan('leaves:approval-reminders')->expectsOutputToContain('0 reminder(s)')->assertSuccessful();
        Carbon::setTestNow(now()->addHours(2));
        $this->artisan('leaves:approval-reminders')->expectsOutputToContain('2 reminder(s)')->assertSuccessful();
        $this->assertTrue(Mail::queued(LeaveApprovalMail::class, fn ($m) => $m->reminder)->count() === 2);
        $this->get($first)->assertSee('A newer "HOD APPROVAL" email replaced this link');
        Carbon::setTestNow(now()->addHours(30));
        $this->artisan('leaves:approval-reminders')->expectsOutputToContain('0 reminder(s)')->assertSuccessful(); // once only

        $this->actingAs($this->hr)->post(route('admin.leaves.resend-approval', $leave), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post(route('admin.leaves.resend-approval', $leave), ['reason' => 'HOD lost the email'])->assertSessionHas('status');
        $this->assertSame(6, count($this->sent('hod')));
        $this->assertSame('HOD lost the email', AuditLog::where('action', 'leave.approval_resent')->sole()->reason);
        $this->get(route('leaves.form', $leave))->assertSee('data-testid="resend-approval"', false)->assertSee('Waiting: email sent to');

        // HR deciding in the app signs the waiting step (HOD); Management then signs (here Annie, in the app).
        $this->post(route('admin.leaves.transition', [$leave, 'approve']), ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $this->get($this->link('chang@bluedale.com.my'))->assertSee('Already decided: approved by Hr Person');
        $this->actingAs($this->super)->post(route('admin.leaves.transition', [$leave, 'approve']), ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $this->assertSame('approved', $leave->fresh()->status);
    }

    public function test_hod_and_management_addresses_are_settings_only_a_super_admin_changes(): void
    {
        $form = collect((new \ReflectionMethod(\App\Http\Controllers\Admin\SettingController::class, 'rules'))
            ->invoke(new \App\Http\Controllers\Admin\SettingController))->keys()->mapWithKeys(fn ($k) => [$k => Setting::get($k)])->all();
        $stored = fn () => json_decode((string) Setting::where('key', 'leave_hod_emails')->value('value'), true);

        $this->actingAs($this->hr)->get('/admin/settings')->assertOk()->assertSee('Only a Super Admin can change these addresses');
        $this->put('/admin/settings', ['leave_hod_emails' => 'hr.choice@example.com'] + $form + ['reason' => 'HR try'])->assertSessionHasNoErrors();
        $this->assertNull($stored()); // ignored for HR Admin
        $this->actingAs($this->super)->put('/admin/settings', ['leave_hod_emails' => 'bad-address'] + $form + ['reason' => 'x'])->assertSessionHasErrors('leave_hod_emails');
        $this->put('/admin/settings', ['leave_hod_emails' => ' New.Hod@example.com; other@example.com '] + $form + ['reason' => 'New HOD'])->assertSessionHasNoErrors();
        $this->assertSame('new.hod@example.com, other@example.com', $stored());
    }

    // ---------- Task 1: one email per recipient, failures isolated and logged ----------

    public function test_recipient_list_parsing(): void
    {
        $this->assertSame(['a@x.com', 'b@y.com', 'c@z.com'], LoanService::emailList(" A@x.com; b@y.com\n c@z.com, ,a@x.com,"));
    }

    public function test_one_rejected_address_never_blocks_the_others_and_is_logged(): void
    {
        Carbon::setTestNow('2026-12-14 09:15:00');
        RejectingTransport::$seen = [];
        Mail::extend('rejecting', fn () => new RejectingTransport);
        config(['mail.mailers.rejecting' => ['transport' => 'rejecting'], 'mail.default' => 'rejecting']);
        app('mail.manager')->forgetMailers();
        Setting::put('report_weekly_recipients', 'Good@Example.com; reject@example.com, other@example.com, bad-address');

        $result = app(ScheduledReportService::class)->run('weekly_leave');

        $this->assertSame('sent', $result['status']);
        $this->assertStringContainsString('Queued 2 separate email(s): good@example.com, other@example.com', $result['message']);
        $this->assertStringContainsString('NOT queued: reject@example.com', $result['message']);
        // One message per address: nobody's mail carries the other recipients.
        $this->assertSame([['good@example.com'], ['reject@example.com'], ['other@example.com']], RejectingTransport::$seen);
        $log = MailDelivery::orderBy('id')->get()->keyBy('email');
        $this->assertSame(['sent', 'failed', 'sent', 'failed'], $log->pluck('status')->values()->all());
        $this->assertStringContainsString('550 5.1.1', $log['reject@example.com']->error);
        $this->assertSame('Not a valid email address; nothing sent.', $log['bad-address']->error);
        $this->assertNotNull($log['good@example.com']->sent_at);

        // Delivery log on the Reports page, and "Send test to one address" (Super Admin) shows the server's answer.
        $this->actingAs($this->super)->get(route('admin.leave-reports.index'))->assertOk()
            ->assertSee('data-testid="delivery-log"', false)->assertSee('550 5.1.1')->assertSee('data-testid="report-test"', false);
        $this->post(route('admin.leave-reports.test'), ['type' => 'weekly_leave', 'email' => 'reject@example.com'])
            ->assertSessionHasErrors('report');
        $this->post(route('admin.leave-reports.test'), ['type' => 'weekly_leave', 'email' => 'lyndon@bluedale.com.my'])->assertSessionHas('status');
        $this->assertSame('sent', MailDelivery::where('note', 'Test')->where('email', 'lyndon@bluedale.com.my')->sole()->status);
        $this->actingAs($this->hr)->post(route('admin.leave-reports.test'), ['type' => 'weekly_leave', 'email' => 'a@b.com'])->assertForbidden();
    }

    public function test_queued_report_mail_marks_failed_after_the_last_try(): void
    {
        $row = MailDelivery::create(['kind' => 'weekly_leave', 'email' => 'x@example.com', 'status' => 'queued']);
        $mail = new LeaveMonitorMail([]);
        $mail->deliveryId = $row->id;
        $mail->failed(new \RuntimeException('Connection to smtp timed out'));
        $this->assertSame(['failed', 'Connection to smtp timed out'], [$row->fresh()->status, $row->fresh()->error]);
    }

    public function test_r27_management_signs_at_the_hod_step_and_their_approval_is_final(): void
    {
        Mail::fake();
        $leave = $this->ask($this->employee('Bala'));

        // Management gets its own sign link at the HOD step (no info-only copy any more).
        $this->assertSame(['gilangeko70@gmail.com', 'annie@bluedale.com.my', 'lyndon@bluedale.com.my'], $this->sent('management'));
        $this->assertSame(0, Mail::queued(LeaveApprovalMail::class, fn ($m) => $m->info)->count());
        $this->assertStringNotContainsString('HOD approved:', Mail::queued(LeaveApprovalMail::class, fn ($m) => $m->step === 'management')->first()->render());
        $this->get($this->link('annie@bluedale.com.my', 'management'))->assertOk()->assertSee('Leave approval (Management)');

        // Annie approves: final, the HOD is not needed, every other link closes.
        $this->post($this->link('annie@bluedale.com.my', 'management'), ['decision' => 'approve', 'sign' => self::SIGNATURE])->assertSessionHas('leave_approval_done');
        $leave->refresh();
        $this->assertSame(['approved', null, 'approved', 'annie@bluedale.com.my'], [$leave->status, $leave->hod_decision, $leave->mgmt_decision, $leave->mgmt_email]);
        $this->assertSame(0, LeaveApprovalToken::where(['leave_id' => $leave->id, 'state' => 'open'])->count());
        $this->assertTrue(AuditLog::where('action', 'leave.management_approved')->sole()->new_values['hod_skipped']);
        $this->get($this->link('lyndon@bluedale.com.my', 'management'))->assertSee('Already decided');

        // In the app too: Gilang (Management) approves a leave still waiting for the HOD: final.
        $gilang = User::factory()->create(['name' => 'Gilang', 'email' => 'gilangeko70@gmail.com'])->assignRole('Employee');
        $leave2 = $this->ask($this->employee('Chen'));
        $this->actingAs($gilang)->get(route('leaves.form', $leave2))->assertSee('Management approval (final step)');
        $this->actingAs($gilang)->post(route('admin.leaves.transition', [$leave2, 'approve']), ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $this->assertSame(['approved', 'Gilang'], [$leave2->fresh()->status, $leave2->fresh()->mgmt_name]);
    }

    public function test_r28_management_who_signed_as_hod_before_r27_can_also_sign_management(): void
    {
        Mail::fake();
        $leave = $this->ask($this->employee('Syaz'));
        // The state of a form from before R27: Annie signed the HOD step, the form waits for Management.
        $leave->update(['hod_decision' => 'approved', 'hod_email' => 'annie@bluedale.com.my', 'hod_name' => 'Annie', 'hod_decided_at' => now()]);
        LeaveApprovalToken::where('leave_id', $leave->id)->update(['state' => 'closed']);
        app(LeaveApprovalService::class)->send($leave, 'management');
        $this->assertContains('annie@bluedale.com.my', $this->sent('management')); // her email gets a Management link too

        $this->actingAs($this->super)->get(route('leaves.form', $leave))->assertSee('Management approval (final step)');
        $this->actingAs($this->super)->post(route('admin.leaves.transition', [$leave, 'approve']), ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $leave->refresh();
        $this->assertSame(['approved', 'approved', 'Annie'], [$leave->status, $leave->mgmt_decision, $leave->mgmt_name]);
    }

    public function test_cancel_or_delete_while_waiting_closes_every_link_with_no_reminder_or_next_email(): void
    {
        Mail::fake();
        $no = 'This leave request was cancelled. This link is no longer valid.';
        $sign = ['decision' => 'approve', 'sign' => self::SIGNATURE, 'comment' => 'OK'];

        // a) Super Admin "Delete leave" while waiting for the HOD.
        $leave = $this->ask($this->employee('Bala'));
        $hodLinks = [$this->link('media3@bluedale.com.my'), $this->link('chang@bluedale.com.my')];
        $this->actingAs($this->super)->post(route('admin.leaves.transition', [$leave, 'cancel']), ['reason' => 'Entered by mistake'])->assertSessionHasNoErrors();
        auth()->logout();
        $this->assertSame(0, LeaveApprovalToken::where(['leave_id' => $leave->id, 'state' => 'open'])->count());
        foreach ($hodLinks as $url) {
            $this->get($url)->assertOk()->assertSee($no)->assertDontSee('data-leave-sign', false);
            $this->post($url, $sign)->assertSessionHasErrors('decision');
        }
        $this->assertNull($leave->fresh()->hod_decided_at);
        $this->assertSame(0, LeaveApprovalToken::where(['leave_id' => $leave->id, 'step' => 'management'])->count()); // the HOD never signed

        // b) The employee withdraws while waiting for Management.
        $leave2 = $this->ask($this->employee('Chen'));
        $this->post($this->link('chang@bluedale.com.my'), $sign)->assertSessionHas('leave_approval_done');
        $mgmtLinks = array_map(fn ($e) => $this->link($e, 'management'), ['annie@bluedale.com.my', 'lyndon@bluedale.com.my']);
        $this->actingAs($leave2->user)->post(route('leaves.cancel', $leave2))->assertSessionHasNoErrors();
        auth()->logout();
        $this->assertSame('cancelled', $leave2->fresh()->status);
        $this->assertSame(0, LeaveApprovalToken::where(['leave_id' => $leave2->id, 'state' => 'open'])->count());
        foreach ($mgmtLinks as $url) {
            $this->get($url)->assertOk()->assertSee($no);
            $this->post($url, $sign)->assertSessionHasErrors('decision');
        }
        $this->assertNull($leave2->fresh()->mgmt_decided_at);

        // No reminders afterwards, and no new approval emails of any kind.
        $before = Mail::queued(LeaveApprovalMail::class)->count();
        Carbon::setTestNow('2026-12-11 15:00:00');
        $this->assertSame(0, app(LeaveApprovalService::class)->remind());
        $this->assertSame($before, Mail::queued(LeaveApprovalMail::class)->count());
    }

    public function test_approve_in_the_app_signs_hod_then_management_like_the_email(): void
    {
        Mail::fake();
        $chang = User::factory()->create(['name' => 'Chang', 'email' => 'chang@bluedale.com.my'])->assignRole('HR Admin');
        $lyndon = User::factory()->create(['name' => 'Lyndon', 'email' => 'lyndon@bluedale.com.my'])->assignRole('Employee');
        $leave = $this->ask($this->employee('Sharifah'));
        $go = fn (User $u, array $data) => $this->actingAs($u)->from(route('leaves.form', $leave))->post(route('admin.leaves.transition', [$leave, 'approve']), $data);

        // Chang (a HOD with an HR account) approves on the web: HOD step only, leave stays pending, Management is emailed.
        $this->actingAs($chang)->get(route('leaves.form', $leave))->assertSee('HOD approval (step 1 of 2)');
        $go($chang, ['signature' => self::SIGNATURE, 'reason' => 'Approve'])->assertSessionHas('status', 'Thank you: approved and signed. The request now goes to Management for the final approval.');
        $leave->refresh();
        $this->assertSame(['pending', 'approved', 'Chang', 'chang@bluedale.com.my'], [$leave->status, $leave->hod_decision, $leave->hod_name, $leave->hod_email]);
        Storage::disk('local')->assertExists($leave->hod_signature);
        $this->assertSame([...['gilangeko70@gmail.com', 'annie@bluedale.com.my', 'lyndon@bluedale.com.my'], ...['gilangeko70@gmail.com', 'annie@bluedale.com.my', 'lyndon@bluedale.com.my']], $this->sent('management'));
        $this->assertSame('app', AuditLog::where('action', 'leave.hod_approved')->sole()->new_values['via']);

        // Chang cannot sign Management too; the HOD's email links are closed.
        $this->actingAs($chang)->get(route('leaves.form', $leave))->assertDontSee('data-testid="leave-decision"', false);
        $go($chang, ['signature' => self::SIGNATURE])->assertSessionHasErrors('reason');
        $this->assertSame(0, LeaveApprovalToken::where(['leave_id' => $leave->id, 'step' => 'hod', 'state' => 'open'])->count());

        // An employee who is not on the Management list cannot open or sign it.
        $other = $this->employee('Other');
        $this->actingAs($other)->get(route('leaves.form', $leave))->assertForbidden();
        $go($other, ['signature' => self::SIGNATURE])->assertForbidden();

        // Lyndon (Management address, plain Employee account) signs on the web: final, approved; Management links close.
        $this->actingAs($lyndon)->get(route('leaves.form', $leave))->assertSee('Management approval (final step)');
        $go($lyndon, ['signature' => self::SIGNATURE])->assertSessionHas('status', 'Thank you: the leave is approved. The employee gets an email with the form.');
        $leave->refresh();
        $this->assertSame(['approved', 'approved', 'Lyndon', $lyndon->id], [$leave->status, $leave->mgmt_decision, $leave->mgmt_name, (int) $leave->approved_by]);
        $this->assertSame(0, LeaveApprovalToken::where(['leave_id' => $leave->id, 'state' => 'open'])->count());
        $this->get($this->link('annie@bluedale.com.my', 'management'))->assertSee('Already decided: approved by Lyndon');
    }

    public function test_super_admin_approves_directly_without_the_hod(): void
    {
        Mail::fake();
        $leave = $this->ask($this->employee('Sharifah'));
        $form = route('leaves.form', $leave);

        // HR sees no direct button; "direct" from HR only signs the HOD step.
        $this->actingAs($this->hr)->get($form)->assertDontSee('data-testid="approve-direct"', false);
        $this->actingAs($this->super)->get($form)->assertSee('data-testid="approve-direct"', false);
        $this->actingAs($this->super)->get(route('admin.leaves.index'))->assertSee('data-testid="approve-direct-link"', false);
        $this->actingAs($this->hr)->get(route('admin.leaves.index'))->assertDontSee('data-testid="approve-direct-link"', false);

        $this->actingAs($this->super)->from($form)->post(route('admin.leaves.transition', [$leave, 'approve']), ['signature' => self::SIGNATURE, 'direct' => 1])
            ->assertSessionHas('status', 'Thank you: the leave is approved. The employee gets an email with the form.');
        $leave->refresh();
        $this->assertSame(['approved', null, 'approved', 'Annie'], [$leave->status, $leave->hod_decision, $leave->mgmt_decision, $leave->mgmt_name]);
        $this->assertSame(0, LeaveApprovalToken::where(['leave_id' => $leave->id, 'state' => 'open'])->count());
        $this->assertTrue(AuditLog::where('action', 'leave.management_approved')->sole()->new_values['hod_skipped']);
        $this->get($form)->assertSee('Not needed: Management approved directly')->assertDontSee('data-testid="approve-direct"', false);
    }

    public function test_direct_approval_is_refused_for_hr(): void
    {
        Mail::fake();
        $leave = $this->ask($this->employee('Sharifah'));
        $this->actingAs($this->hr)->post(route('admin.leaves.transition', [$leave, 'approve']), ['signature' => self::SIGNATURE, 'direct' => 1])->assertForbidden();
        $this->assertSame('pending', $leave->fresh()->status);
    }

    public function test_every_approval_email_carries_the_form_pdf_with_the_attachments(): void
    {
        Mail::fake();
        $leave = $this->ask($this->employee('Bala'));
        $png = (function () {
            $im = imagecreatetruecolor(300, 400);
            ob_start();
            imagepng($im);

            return (string) ob_get_clean();
        })();
        Storage::disk('local')->put("leave-proofs/{$leave->id}/mc.png", $png);
        $leave->update(['attachments' => [['path' => "leave-proofs/{$leave->id}/mc.png", 'name' => 'mc.png', 'mime' => 'image/png', 'size' => strlen($png)]]]);
        $pdfOf = function (LeaveApprovalMail $m): string {
            $this->assertCount(1, $m->attachments());

            return (string) $m->attachments()[0]->attachWith(fn () => null, fn ($data) => $data());
        };
        $pages = fn (string $pdf) => preg_match_all('#/Type\s*/Page(?![s\w])#', $pdf);

        $hod = Mail::queued(LeaveApprovalMail::class, fn ($m) => ! $m->info)->first();
        $mgmt = Mail::queued(LeaveApprovalMail::class, fn ($m) => $m->step === 'management')->first();
        $this->assertSame(2, $pages($pdfOf($hod)));  // the letter + the MC photo
        $this->assertSame(2, $pages($pdfOf($mgmt))); // Management's link at the HOD step too
        $this->assertStringContainsString('in the attached PDF after the letter', $hod->render());

        $this->post($this->link('chang@bluedale.com.my'), ['decision' => 'approve', 'sign' => self::SIGNATURE, 'comment' => 'OK']);
        $this->assertSame(2, $pages($pdfOf(Mail::queued(LeaveApprovalMail::class, fn ($m) => $m->step === 'management')->first())));
    }

    public function test_super_admin_deletes_leave_for_good_one_or_many_and_it_leaves_the_roster(): void
    {
        Mail::fake();
        $bala = $this->employee('Bala');
        $leave = $this->ask($bala);
        $board = app(\App\Services\LeaveBoardService::class);
        $has = fn () => str_contains(json_encode($board->yearSheet(2026)), '- AL'); // only approved leave is in the month cells
        $this->actingAs($this->hr)->post(route('admin.leaves.transition', [$leave, 'approve']), ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $this->actingAs($this->super)->post(route('admin.leaves.transition', [$leave, 'approve']), ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $this->assertSame('approved', $leave->fresh()->status);
        $this->assertTrue($has());
        $files = [$leave->fresh()->applicant_signature, $leave->fresh()->hod_signature];
        Storage::disk('local')->assertExists($files);

        // Super Admin sees Delete (permanent) and Cancel; HR Admin only Cancel and cannot delete.
        $this->actingAs($this->super)->get(route('leaves.form', $leave))->assertSee('data-testid="delete-leave"', false)->assertSee('Cancel leave');
        $this->actingAs($this->hr)->get(route('leaves.form', $leave))->assertSee('Cancel leave')->assertDontSee('data-testid="delete-leave"', false);
        $this->actingAs($this->hr)->post(route('admin.leaves.destroy', $leave), ['reason' => 'Mistake'])->assertForbidden();
        $this->actingAs($this->hr)->get(route('admin.leaves.index'))->assertDontSee('data-testid="bulk-delete"', false);

        $this->actingAs($this->super)->post(route('admin.leaves.destroy', $leave))->assertSessionHasErrors('reason');
        $this->actingAs($this->super)->post(route('admin.leaves.destroy', $leave), ['reason' => 'Entered by mistake'])->assertRedirect(route('admin.leaves.index'));
        $this->assertNull(Leave::find($leave->id));
        $this->assertFalse($has());
        Storage::disk('local')->assertMissing($files);
        $this->assertSame(0, LeaveApprovalToken::where('leave_id', $leave->id)->count());
        $log = AuditLog::where('action', 'leave.deleted')->sole();
        $this->assertSame(['Entered by mistake', 'Bala', 'approved'], [$log->reason, $log->old_values['employee'], $log->old_values['status']]);

        // Bulk: tick two, one reason.
        $a = $this->ask($this->employee('Chen'));
        $b = $this->ask($this->employee('Dan'));
        $this->actingAs($this->super)->get(route('admin.leaves.index'))->assertSee('data-testid="bulk-delete"', false)->assertSee('name="ids[]" value="'.$a->id.'"', false);
        $this->actingAs($this->super)->post(route('admin.leaves.destroy-many'), ['ids' => [$a->id, $b->id]])->assertSessionHasErrors('reason');
        $this->actingAs($this->super)->post(route('admin.leaves.destroy-many'), ['ids' => [$a->id, $b->id], 'reason' => 'Test data'])->assertSessionHas('status');
        $this->assertSame(0, Leave::whereIn('id', [$a->id, $b->id])->count());
        $this->assertSame(3, AuditLog::where('action', 'leave.deleted')->count());

        // Admin > Leave tabs: no Whole year tab; the roster page prints and exports itself.
        $this->actingAs($this->super)->get(route('admin.leave-board.index'))->assertDontSee('>Whole year<', false)
            ->assertSee('data-testid="roster-print"', false)->assertSee('data-testid="roster-excel"', false);
    }

    /**
     * Server case leave #6 (R19): Annie (Super Admin, also a Management address) approved Gilang's leave in the app,
     * then pressed "Delete leave". In R19 that button only cancelled it, and the page hid the result, so the leave
     * stayed in Leave records. Now it is deleted for good, with a visible message, files, links and balance cleaned up.
     */
    public function test_annie_deletes_the_leave_she_approved_from_its_form(): void
    {
        Mail::fake();
        $gilang = $this->employee('Gilang');
        $service = app(\App\Services\LeaveService::class);
        $before = $service->balance($gilang, 2026)['balance'];
        $leave = $this->ask($gilang);
        Storage::disk('local')->put("leave-proofs/{$leave->id}/mc.png", 'png');
        $leave->update(['attachments' => [['path' => "leave-proofs/{$leave->id}/mc.png", 'name' => 'mc.png', 'mime' => 'image/png', 'size' => 3]]]);

        $this->post($this->link('chang@bluedale.com.my'), ['decision' => 'approve', 'sign' => self::SIGNATURE]);
        $this->actingAs($this->super)->post(route('admin.leaves.transition', [$leave, 'approve']), ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $leave->refresh();
        $this->assertSame('approved', $leave->status);
        $this->assertSame($before - 5, $service->balance($gilang, 2026)['balance']);
        $files = ["leave-proofs/{$leave->id}/mc.png", $leave->applicant_signature, $leave->hod_signature, $leave->mgmt_signature];
        Storage::disk('local')->assertExists($files);

        $this->actingAs($this->super)->get(route('leaves.form', $leave))->assertSee('data-testid="delete-leave"', false);
        $this->actingAs($this->super)->from(route('leaves.form', $leave))->followingRedirects()
            ->post(route('admin.leaves.destroy', $leave), ['reason' => 'Delete'])
            ->assertOk()->assertSee('Leave deleted. It is gone from Leave records and the leave roster.');

        $this->assertNull(Leave::find($leave->id));
        $this->actingAs($this->super)->get(route('leaves.form', $leave->id))->assertNotFound();
        $this->actingAs($this->super)->get(route('admin.leaves.index'))->assertDontSee('Family trip'); // the leave's reason line is gone from the list
        $this->assertStringNotContainsString('- AL', json_encode(app(\App\Services\LeaveBoardService::class)->yearSheet(2026)));
        $this->assertSame($before, $service->balance($gilang, 2026)['balance']);
        Storage::disk('local')->assertMissing($files);
        $this->assertSame(['Delete', 'Gilang', 'approved'], [
            ($log = AuditLog::where('action', 'leave.deleted')->sole())->reason, $log->old_values['employee'], $log->old_values['status']]);

        // A leave still waiting for HOD: its open email links stop working when it is deleted.
        $waiting = $this->ask($gilang);
        $url = $this->link('chang@bluedale.com.my');
        $this->assertGreaterThan(0, LeaveApprovalToken::where(['leave_id' => $waiting->id, 'state' => 'open'])->count());
        $this->actingAs($this->super)->post(route('admin.leaves.destroy', $waiting), ['reason' => 'Duplicate'])->assertSessionHasNoErrors();
        $this->assertSame(0, LeaveApprovalToken::where('leave_id', $waiting->id)->count());
        auth()->logout();
        $this->get($url)->assertDontSee('data-leave-sign', false);
    }

}

/** Test mail transport: records each message's recipients and refuses reject@example.com like a real SMTP server. */
class RejectingTransport extends AbstractTransport
{
    public static array $seen = [];

    protected function doSend(SentMessage $message): void
    {
        $to = array_map(fn ($a) => $a->getAddress(), $message->getEnvelope()->getRecipients());
        self::$seen[] = $to;
        if (in_array('reject@example.com', $to, true)) {
            throw new TransportException('550 5.1.1 <reject@example.com>: Recipient address rejected: User unknown');
        }
    }

    public function __toString(): string
    {
        return 'rejecting://';
    }

}
