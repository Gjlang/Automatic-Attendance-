<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\SettingController;
use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\LoanUpdate;
use App\Services\LoanService;
use Carbon\Carbon;
use Database\Seeders\AssetSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** "Today" is Thursday 2026-12-03, as in AssetLoanTest. */
class LoanEmailGapsTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $hr;

    private User $annie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, AssetSeeder::class]);
        Notification::fake();
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->staff = User::factory()->create(['name' => 'Borrower Bee'])->assignRole('Employee');
        $this->hr = User::factory()->create(['name' => 'Hr Person'])->assignRole('HR Admin');
        $this->annie = User::factory()->create(['name' => 'Annie', 'email' => 'annie@bluedale.com.my'])->assignRole('Super Admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function asset(string $code): Asset
    {
        return Asset::where('code', $code)->firstOrFail();
    }

    private function borrow(User $user, array $codes, string $from = '2026-12-07', string $to = '2026-12-08')
    {
        return $this->actingAs($user)->post('/borrow', [
            'asset_ids' => array_map(fn ($c) => $this->asset($c)->id, $codes), 'date_out' => $from, 'expected_return' => $to,
        ]);
    }

    private function loan(User $user, string $code, string $from, string $to, string $status = 'approved'): Loan
    {
        $request = LoanRequest::create(['user_id' => $user->id, 'status' => in_array($status, ['pending', 'cancelled'], true) ? $status : 'approved']);

        return $request->loans()->create(['asset_id' => $this->asset($code)->id, 'user_id' => $user->id,
            'date_out' => $from, 'expected_return' => $to, 'status' => $status]);
    }

    private function lastRequest(): LoanRequest
    {
        return LoanRequest::latest('id')->firstOrFail();
    }

    private function sentKind(User $to, string $kind): bool
    {
        return Notification::sent($to, LoanUpdate::class)->contains(fn (LoanUpdate $n) => $n->kind === $kind);
    }

    /** Every current setting value, as the settings form would post it back. */
    private function settingsForm(): array
    {
        return collect((new \ReflectionMethod(SettingController::class, 'rules'))->invoke(new SettingController))
            ->keys()->mapWithKeys(fn ($k) => [$k => Setting::get($k)])->all();
    }

    // ---------- Task 1: approval-email recipients ----------

    public function test_default_sends_new_request_email_only_to_annie_not_hr(): void
    {
        $this->assertSame('annie@bluedale.com.my', Setting::get('loan_approval_email_recipients'));
        $this->borrow($this->staff, ['L01'])->assertSessionHasNoErrors();

        $this->assertTrue($this->sentKind($this->annie, 'submitted'));
        $this->assertFalse($this->sentKind($this->hr, 'submitted'));
        $this->assertTrue($this->sentKind($this->staff, 'received'));
    }

    public function test_configured_list_is_matched_case_insensitively_and_can_hold_several(): void
    {
        $other = User::factory()->create(['email' => 'boss@bluedale.com.my'])->assignRole('Super Admin');
        Setting::put('loan_approval_email_recipients', ' ANNIE@bluedale.com.my , boss@bluedale.com.my');
        $this->borrow($this->staff, ['L01']);

        $this->assertTrue($this->sentKind($this->annie, 'submitted'));
        $this->assertTrue($this->sentKind($other, 'submitted'));
        $this->assertFalse($this->sentKind($this->hr, 'submitted'));
    }

    public function test_empty_setting_falls_back_to_every_approver(): void
    {
        Setting::put('loan_approval_email_recipients', null);
        $this->borrow($this->staff, ['L01']);

        $this->assertTrue($this->sentKind($this->annie, 'submitted'));
        $this->assertTrue($this->sentKind($this->hr, 'submitted'));
    }

    public function test_no_configured_recipient_still_qualifying_falls_back_to_every_approver(): void
    {
        $this->annie->update(['status' => 'inactive']);
        $this->borrow($this->staff, ['L01']);

        $this->assertTrue($this->sentKind($this->hr, 'submitted'));
        $this->assertFalse($this->sentKind($this->annie, 'submitted'));
    }

    public function test_hr_admin_can_still_approve_without_the_email(): void
    {
        $this->borrow($this->staff, ['L01']);
        $this->actingAs($this->hr)->post(route('admin.loan-requests.approve', $this->lastRequest()))->assertSessionHasNoErrors();

        $this->assertSame('approved', $this->lastRequest()->status);
    }

    public function test_digest_still_goes_to_every_approver(): void
    {
        $this->loan($this->staff, 'C01', '2026-11-20', '2026-11-30');
        app(LoanService::class)->sendReminders();

        $this->assertTrue($this->sentKind($this->hr, 'digest'));
        $this->assertTrue($this->sentKind($this->annie, 'digest'));
    }

    public function test_settings_reject_addresses_that_are_not_active_approvers(): void
    {
        User::factory()->create(['email' => 'left@bluedale.com.my', 'status' => 'inactive'])->assignRole('Super Admin');
        $form = $this->settingsForm() + ['reason' => 'Recipients'];

        foreach (['nobody@bluedale.com.my', 'left@bluedale.com.my', $this->staff->email, 'annie@bluedale.com.my, nobody@bluedale.com.my'] as $bad) {
            $this->actingAs($this->annie)->put('/admin/settings', ['loan_approval_email_recipients' => $bad] + $form)
                ->assertSessionHasErrors('loan_approval_email_recipients');
        }
        $this->assertSame('annie@bluedale.com.my', Setting::get('loan_approval_email_recipients'));

        $this->actingAs($this->annie)->put('/admin/settings', ['loan_approval_email_recipients' => ' Annie@bluedale.com.my,'.strtoupper($this->hr->email)] + $form)
            ->assertSessionHasNoErrors();
        $this->assertSame('annie@bluedale.com.my, '.strtolower($this->hr->email), Setting::get('loan_approval_email_recipients'));
        $this->assertSame('Recipients', AuditLog::where('action', 'settings.updated')->latest('id')->first()->reason);

        $this->actingAs($this->annie)->put('/admin/settings', ['loan_approval_email_recipients' => ''] + $form)->assertSessionHasNoErrors();
        $this->assertNull(Setting::get('loan_approval_email_recipients'));
    }

    public function test_unchanged_stale_recipient_does_not_block_other_settings(): void
    {
        $this->annie->update(['status' => 'inactive']);
        $super = User::factory()->create()->assignRole('Super Admin');

        $this->actingAs($super)->put('/admin/settings', ['loan_review_link_days' => 3, 'reason' => 'x'] + $this->settingsForm())
            ->assertSessionHasNoErrors();
        $this->assertEquals(3, Setting::get('loan_review_link_days'));
    }

    // ---------- Task 2: review page ----------

    public function test_review_page_shows_request_and_get_changes_nothing(): void
    {
        $this->borrow($this->staff, ['L01', 'C02']);
        $req = $this->lastRequest();
        $audits = AuditLog::count();

        $this->actingAs($this->annie)->get(route('admin.loan-requests.show', $req))->assertOk()
            ->assertSee('Borrower Bee')->assertSee('L01')->assertSee('C02')->assertSee('Laptop')->assertSee('Camera')
            ->assertSee('Mon 07 Dec 2026')->assertSee('Tue 08 Dec 2026')->assertSee('Pending')
            ->assertSee('Stock for these dates')->assertSee('Do not approve')->assertSee('name="_token"', false);

        $this->assertSame('pending', $req->fresh()->status);
        $this->assertSame(['pending', 'pending'], $req->loans()->pluck('status')->all());
        $this->assertSame($audits, AuditLog::count());
    }

    public function test_review_page_needs_login_and_permission(): void
    {
        $this->borrow($this->staff, ['L01']);
        $req = $this->lastRequest();
        auth()->logout();

        $this->get(route('admin.loan-requests.show', $req))->assertRedirect(route('login'));
        $this->actingAs($this->staff)->get(route('admin.loan-requests.show', $req))->assertForbidden();
        $this->actingAs($this->hr)->get(route('admin.loan-requests.show', $req))->assertOk();
    }

    public function test_signed_link_works_until_it_expires_and_cannot_be_tampered(): void
    {
        $this->borrow($this->staff, ['L01']);
        $this->borrow($this->staff, ['P01']);
        [$first, $second] = LoanRequest::orderBy('id')->get()->all();
        $link = URL::temporarySignedRoute('admin.loan-requests.show', now()->addDays(7), ['loanRequest' => $first->id], absolute: false);

        $this->actingAs($this->annie)->get($link)->assertOk();
        $this->actingAs($this->annie)->get($link.'x')->assertForbidden();
        $this->actingAs($this->annie)->get(str_replace("/loan-requests/{$first->id}?", "/loan-requests/{$second->id}?", $link))->assertForbidden();
        // A valid signature does not replace login + permission.
        $this->actingAs($this->staff)->get($link)->assertForbidden();

        Carbon::setTestNow('2026-12-10 10:00:01');
        $this->flushSession(); // a fresh sign-in, not the idle-logout of the old session
        $this->actingAs($this->annie)->get($link)->assertForbidden();
        $this->actingAs($this->annie)->get(route('admin.loan-requests.show', $first))->assertOk();
    }

    public function test_email_links_to_signed_review_page_with_configured_expiry(): void
    {
        Setting::put('loan_review_link_days', 3);
        $this->borrow($this->staff, ['L01']);
        $req = $this->lastRequest();
        $html = (string) (new LoanUpdate('submitted', $req->loans, app(LoanService::class)->stock($req)))->toMail($this->annie)->render();

        $this->assertStringContainsString("/admin/loan-requests/{$req->id}?expires=".now()->addDays(3)->getTimestamp(), $html);
        $this->assertStringContainsString('signature=', $html);
        $this->assertStringContainsString('review in the app', $html);
    }

    public function test_approve_and_reject_from_review_page_and_no_double_decision(): void
    {
        $this->borrow($this->staff, ['L01']);
        $this->borrow($this->staff, ['P01']);
        [$a, $b] = LoanRequest::orderBy('id')->get()->all();
        $page = route('admin.loan-requests.show', $a);

        $this->actingAs($this->annie)->from($page)->post(route('admin.loan-requests.approve', $a))->assertRedirect($page);
        $this->assertSame('approved', $a->fresh()->status);
        $this->actingAs($this->hr)->post(route('admin.loan-requests.reject', $a))->assertSessionHasErrors('request');
        $this->assertSame('approved', $a->fresh()->status);

        $this->actingAs($this->annie)->post(route('admin.loan-requests.reject', $b), ['reason' => 'Needed for audit week'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $b->fresh()->status);
        $this->actingAs($this->annie)->post(route('admin.loan-requests.approve', $b))->assertSessionHasErrors('request');
        $this->assertSame('rejected', $b->fresh()->status);
    }

    public function test_decided_and_cancelled_requests_show_who_and_when_without_buttons(): void
    {
        $this->borrow($this->staff, ['L01']);
        $req = $this->lastRequest();
        $this->actingAs($this->annie)->post(route('admin.loan-requests.reject', $req), ['reason' => 'Not this week']);

        $this->actingAs($this->hr)->get(route('admin.loan-requests.show', $req))->assertOk()
            ->assertSee('Decided by')->assertSee('Annie')->assertSee('03 Dec 2026 10:00')->assertSee('Not this week')
            ->assertDontSee('Do not approve')->assertDontSee(route('admin.loan-requests.approve', $req));

        $this->borrow($this->staff, ['L02']);
        $cancelled = $this->lastRequest();
        $this->actingAs($this->staff)->post(route('loans.cancel', $cancelled->loans->first()));
        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->actingAs($this->hr)->get(route('admin.loan-requests.show', $cancelled))->assertOk()
            ->assertSee('Cancelled by the borrower')->assertDontSee('Do not approve');
    }

    public function test_list_page_links_each_request_to_its_page(): void
    {
        $this->borrow($this->staff, ['L01']);
        $req = $this->lastRequest();

        $this->actingAs($this->hr)->get(route('admin.assets-loans'))->assertOk()
            ->assertSee(route('admin.loan-requests.show', $req))->assertSee('Reason (shown to the borrower)');
    }

    // ---------- Task 3: stock ----------

    public function test_stock_counts_overlaps_from_other_requests_only(): void
    {
        $other = User::factory()->create()->assignRole('Employee');
        $this->loan($other, 'L03', '2026-12-08', '2026-12-09', 'pending');     // overlaps: taken
        $this->loan($other, 'L04', '2026-12-05', '2026-12-07', 'approved');    // overlaps: taken
        $this->loan($other, 'L05', '2026-12-07', '2026-12-08', 'cancelled');   // cancelled: free
        $this->loan($other, 'L06', '2026-12-20', '2026-12-21', 'approved');    // other dates: free
        $this->borrow($this->staff, ['L01', 'L02', 'C01'])->assertSessionHasNoErrors();

        $stock = collect(app(LoanService::class)->stock($this->lastRequest()))->keyBy('category');

        $this->assertSame(['category' => 'Laptop', 'total' => 6, 'free' => 4, 'requested' => 2, 'free_after' => 2, 'unavailable' => []], $stock['Laptop']);
        $this->assertSame(['category' => 'Camera', 'total' => 7, 'free' => 7, 'requested' => 1, 'free_after' => 6, 'unavailable' => []], $stock['Camera']);
        $this->assertFalse(LoanService::stockHasProblem($stock->values()->all()));
    }

    public function test_two_overlapping_pending_requests_see_each_other(): void
    {
        $other = User::factory()->create()->assignRole('Employee');
        $this->borrow($other, ['P01', 'P02'], '2026-12-08', '2026-12-10')->assertSessionHasNoErrors();
        $this->borrow($this->staff, ['P03'])->assertSessionHasNoErrors();
        [$first, $second] = LoanRequest::orderBy('id')->get()->all();
        $service = app(LoanService::class);

        $this->assertSame([6, 5, 2, 3], array_values(array_intersect_key($service->stock($first)[0], array_flip(['total', 'free', 'requested', 'free_after']))));
        $this->assertSame([6, 4, 1, 3], array_values(array_intersect_key($service->stock($second)[0], array_flip(['total', 'free', 'requested', 'free_after']))));

        // Cancelling the other request frees its phones.
        foreach ($first->loans as $loan) {
            $this->actingAs($other)->post(route('loans.cancel', $loan));
        }
        $this->assertSame(6, $service->stock($second)[0]['free']);
    }

    public function test_unavailable_asset_gives_a_warning_on_page_and_in_email(): void
    {
        $this->borrow($this->staff, ['L01', 'L02'])->assertSessionHasNoErrors();
        $req = $this->lastRequest();

        // The email reads stock when it is sent: no problem yet.
        $sent = Notification::sent($this->annie, LoanUpdate::class)->first(fn ($n) => $n->kind === 'submitted');
        $this->assertStringNotContainsString('Warning', (string) $sent->toMail($this->annie)->render());
        $this->assertSame(['category' => 'Laptop', 'total' => 6, 'free' => 6, 'requested' => 2, 'free_after' => 4, 'unavailable' => []], app(LoanService::class)->stock($req)[0]);

        $this->asset('L01')->update(['is_active' => false]);
        $live = app(LoanService::class)->stock($req);
        $this->assertSame(5, $live[0]['total']);
        $this->assertSame(['L01'], $live[0]['unavailable']);
        $this->assertTrue(LoanService::stockHasProblem($live));

        $this->actingAs($this->annie)->get(route('admin.loan-requests.show', $req))->assertOk()
            ->assertSee('Warning: not enough free stock')->assertSee('(L01)');

        // Sent (or retried) after the change: the email warns too.
        $warned = (string) $sent->toMail($this->annie)->render();
        $this->assertStringContainsString('Warning', $warned);
        $this->assertStringContainsString('(L01)', $warned);
    }

    public function test_negative_free_after_is_a_problem(): void
    {
        $this->assertTrue(LoanService::stockHasProblem([['free_after' => -1, 'unavailable' => []]]));
        $this->assertFalse(LoanService::stockHasProblem([['free_after' => 0, 'unavailable' => []]]));
        $this->assertFalse(LoanService::stockHasProblem([]));
    }

    // ---------- Task 4: rejection reason ----------

    public function test_reject_with_reason_is_stored_audited_emailed_and_shown(): void
    {
        $this->borrow($this->staff, ['L01']);
        $req = $this->lastRequest();
        $this->actingAs($this->annie)->post(route('admin.loan-requests.reject', $req), ['reason' => '  Laptops kept for the audit  '])->assertSessionHasNoErrors();

        $this->assertSame('Laptops kept for the audit', $req->fresh()->rejection_reason);
        $audit = AuditLog::where('action', 'loan.rejected')->firstOrFail();
        $this->assertSame('Laptops kept for the audit', $audit->new_values['rejection_reason']);

        $sent = Notification::sent($this->staff, LoanUpdate::class)->first(fn ($n) => $n->kind === 'rejected');
        $html = (string) $sent->toMail($this->staff)->render();
        $this->assertStringContainsString('Laptops kept for the audit', $html);
        $this->assertStringContainsString('Sorry, your borrow request was rejected.', $html);

        $this->actingAs($this->staff)->get(route('loans.mine'))->assertOk()->assertSee('Reason: Laptops kept for the audit');
    }

    public function test_reject_without_reason_keeps_todays_text(): void
    {
        $this->borrow($this->staff, ['L01']);
        $req = $this->lastRequest();
        $this->actingAs($this->annie)->post(route('admin.loan-requests.reject', $req), ['reason' => ''])->assertSessionHasNoErrors();

        $this->assertNull($req->fresh()->rejection_reason);
        $this->assertSame(['status' => 'rejected'], AuditLog::where('action', 'loan.rejected')->firstOrFail()->new_values);
        $html = (string) Notification::sent($this->staff, LoanUpdate::class)->first(fn ($n) => $n->kind === 'rejected')->toMail($this->staff)->render();
        $this->assertStringNotContainsString('Reason:', $html);
        $this->actingAs($this->staff)->get(route('loans.mine'))->assertOk()->assertDontSee('Reason:');
    }

    public function test_reason_is_limited_to_500_characters(): void
    {
        $this->borrow($this->staff, ['L01']);
        $req = $this->lastRequest();

        $this->actingAs($this->annie)->post(route('admin.loan-requests.reject', $req), ['reason' => str_repeat('a', 501)])->assertSessionHasErrors('reason');
        $this->assertSame('pending', $req->fresh()->status);
    }

    // ---------- Task 5: richer emails + reminder settings ----------

    public function test_received_and_approved_emails_show_item_details_and_my_loans_link(): void
    {
        $this->borrow($this->staff, ['L01']);
        $received = Notification::sent($this->staff, LoanUpdate::class)->first(fn ($n) => $n->kind === 'received');
        $html = (string) $received->toMail($this->staff)->render();
        foreach (['L01', $this->asset('L01')->name, 'Category: Laptop', '07 Dec 2026 to 08 Dec 2026', 'Status: Waiting for approval', route('loans.mine')] as $text) {
            $this->assertStringContainsString(e($text), $html);
        }

        $this->actingAs($this->annie)->post(route('admin.loan-requests.approve', $this->lastRequest()));
        $approved = Notification::sent($this->staff, LoanUpdate::class)->first(fn ($n) => $n->kind === 'approved');
        $html = (string) $approved->toMail($this->staff)->render();
        foreach (['Category: Laptop', 'Status: Reserved', route('loans.mine')] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_due_soon_days_setting(): void
    {
        $three = $this->loan($this->staff, 'C01', '2026-12-01', '2026-12-06');
        $tomorrow = $this->loan($this->staff, 'C02', '2026-12-01', '2026-12-04');
        $today = $this->loan($this->staff, 'C03', '2026-12-01', '2026-12-03');

        Setting::put('loan_due_soon_days', 3);
        [$sent, , $plan] = app(LoanService::class)->sendReminders();

        $this->assertSame(2, $sent);
        $this->assertSame(['C01' => 'due_soon', 'C03' => 'due_today'], collect($plan)->mapWithKeys(fn ($p) => [$p['loan']->asset->code => $p['kind']])->all());
        $this->assertNull($tomorrow->fresh()->last_reminder_at);
        $html = (string) (new LoanUpdate('due_soon', new Collection([$three->fresh()])))->toMail($this->staff)->render();
        $this->assertStringContainsString('Please return this item by 06 Dec 2026.', $html);
    }

    public function test_due_soon_default_is_todays_due_tomorrow(): void
    {
        $this->loan($this->staff, 'C02', '2026-12-01', '2026-12-04');
        $this->loan($this->staff, 'C01', '2026-12-01', '2026-12-06');
        [, , $plan] = app(LoanService::class)->sendReminders();

        $this->assertSame(['C02' => 'due_tomorrow'], collect($plan)->mapWithKeys(fn ($p) => [$p['loan']->asset->code => $p['kind']])->all());
    }

    public function test_overdue_interval_setting(): void
    {
        Setting::put('loan_overdue_reminder_interval_days', 3);
        $recent = $this->loan($this->staff, 'C01', '2026-11-20', '2026-11-25');
        $recent->forceFill(['last_reminder_at' => '2026-12-01 09:00:00', 'overdue_reminders_sent' => 1])->save();
        $due = $this->loan($this->staff, 'C02', '2026-11-20', '2026-11-25');
        $due->forceFill(['last_reminder_at' => '2026-11-30 09:00:00', 'overdue_reminders_sent' => 1])->save();
        $first = $this->loan($this->staff, 'C03', '2026-11-20', '2026-12-02'); // never reminded as overdue: goes at once

        app(LoanService::class)->sendReminders();

        $this->assertSame(1, $recent->fresh()->overdue_reminders_sent);
        $this->assertSame(2, $due->fresh()->overdue_reminders_sent);
        $this->assertSame(1, $first->fresh()->overdue_reminders_sent);
    }

    public function test_overdue_interval_default_is_every_three_days(): void
    {
        $waits = $this->loan($this->staff, 'C01', '2026-11-20', '2026-11-25');
        $waits->forceFill(['last_reminder_at' => '2026-12-01 09:00:00', 'overdue_reminders_sent' => 1])->save();
        $due = $this->loan($this->staff, 'C02', '2026-11-20', '2026-11-25');
        $due->forceFill(['last_reminder_at' => '2026-11-30 09:00:00', 'overdue_reminders_sent' => 1])->save();

        $this->assertSame(1, app(LoanService::class)->sendReminders()[0]);
        $this->assertSame(2, $due->fresh()->overdue_reminders_sent);
    }

    public function test_overdue_max_default_is_five_and_zero_means_no_limit(): void
    {
        $loan = $this->loan($this->staff, 'C01', '2026-11-20', '2026-11-25');
        $loan->forceFill(['last_reminder_at' => '2026-11-20 09:00:00', 'overdue_reminders_sent' => 5])->save();
        $this->assertSame(0, app(LoanService::class)->sendReminders()[0]); // capped at 5

        Setting::put('loan_overdue_reminder_max', 0);
        $this->assertSame(1, app(LoanService::class)->sendReminders()[0]);
        $this->assertSame(6, $loan->fresh()->overdue_reminders_sent);
    }

    public function test_dry_run_lists_and_sends_nothing(): void
    {
        $loan = $this->loan($this->staff, 'C01', '2026-11-20', '2026-11-25');

        $this->artisan('loans:remind', ['--dry-run' => true])
            ->expectsTable(['Reminder', 'Asset', 'Borrower', 'Due'], [['overdue', 'C01', 'Borrower Bee', '25 Nov 2026']])
            ->expectsOutputToContain('Dry run: 1 reminder(s) would be sent. Items in overdue digest: 1. Nothing was sent or changed.')
            ->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertNull($loan->fresh()->last_reminder_at);
        $this->assertSame(0, $loan->fresh()->overdue_reminders_sent);
        $this->assertNull(Setting::get(LoanService::DIGEST_MARKER));

        $this->artisan('loans:remind')->expectsOutput('Reminders sent: 1. Items in overdue digest: 1.')->assertSuccessful();
    }

    public function test_digest_once_a_day_via_stored_marker_even_if_cache_is_cleared(): void
    {
        $this->loan($this->staff, 'C01', '2026-11-20', '2026-11-25');
        $service = app(LoanService::class);

        $this->assertSame(1, $service->sendReminders()[1]);
        $this->assertSame('2026-12-03', Setting::get(LoanService::DIGEST_MARKER));
        cache()->flush();
        $this->assertSame(0, $service->sendReminders()[1]);

        Carbon::setTestNow('2026-12-04 10:00:00');
        $this->assertSame(1, $service->sendReminders()[1]);
    }

    // ---------- Task 6: stale guard + master switch ----------

    public function test_stale_guard_skips_items_no_longer_in_that_state(): void
    {
        $approved = $this->loan($this->staff, 'L01', '2026-12-07', '2026-12-08');
        $still = $this->loan($this->staff, 'L02', '2026-12-07', '2026-12-08');
        $notice = new LoanUpdate('approved', new Collection([$approved, $still]));
        $approved->update(['status' => 'cancelled']);

        $this->assertTrue($notice->shouldSend($this->staff, 'mail'));
        $this->assertSame([$still->id], $notice->loans->modelKeys());

        $still->update(['status' => 'cancelled']);
        $this->assertFalse((new LoanUpdate('approved', new Collection([$still])))->shouldSend($this->staff, 'database'));
    }

    public function test_stale_guard_for_rejected_and_reminders(): void
    {
        $rejected = $this->loan($this->staff, 'L01', '2026-12-07', '2026-12-08', 'rejected');
        $this->assertTrue((new LoanUpdate('rejected', new Collection([$rejected])))->shouldSend($this->staff, 'mail'));
        $rejected->update(['status' => 'pending']);
        $this->assertFalse((new LoanUpdate('rejected', new Collection([$rejected])))->shouldSend($this->staff, 'mail'));

        foreach (['due_tomorrow', 'due_soon', 'due_today', 'overdue'] as $kind) {
            $loan = $this->loan($this->staff, 'C01', '2026-11-20', '2026-11-25');
            $this->assertTrue((new LoanUpdate($kind, new Collection([$loan])))->shouldSend($this->staff, 'mail'), $kind);
            $loan->update(['status' => 'returned', 'returned_on' => '2026-12-02']);
            $this->assertFalse((new LoanUpdate($kind, new Collection([$loan])))->shouldSend($this->staff, 'mail'), $kind);
        }
    }

    public function test_other_kinds_are_not_filtered(): void
    {
        $loan = $this->loan($this->staff, 'L01', '2026-12-01', '2026-12-02', 'returned');
        $this->assertTrue((new LoanUpdate('returned', new Collection([$loan])))->shouldSend($this->staff, 'mail'));
    }

    public function test_emails_on_by_default(): void
    {
        $this->assertTrue(Setting::get('loan_emails_enabled'));
        $this->borrow($this->staff, ['L01']);

        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n, $channels) => $n->kind === 'received' && $channels === ['database', 'mail']);
        Notification::assertSentTo($this->annie, LoanUpdate::class, fn ($n, $channels) => $n->kind === 'submitted' && in_array('mail', $channels, true));
    }

    public function test_emails_off_keeps_in_app_notices_and_the_flow(): void
    {
        Setting::put('loan_emails_enabled', false);
        $this->borrow($this->staff, ['L01'])->assertSessionHasNoErrors();
        $req = $this->lastRequest();
        $this->actingAs($this->annie)->post(route('admin.loan-requests.approve', $req))->assertSessionHasNoErrors();

        $this->assertSame('approved', $req->fresh()->status);
        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n, $channels) => $n->kind === 'approved' && $channels === ['database']);
        Notification::assertSentTo($this->annie, LoanUpdate::class, fn ($n, $channels) => $n->kind === 'submitted' && $channels === ['database']);
        foreach (Notification::sent($this->staff, LoanUpdate::class) as $n) {
            $this->assertFalse($n->shouldSend($this->staff, 'mail'));
        }
    }

    public function test_email_switch_is_saved_with_audit_reason_and_old_forms_do_not_flip_it(): void
    {
        $form = $this->settingsForm();

        $this->actingAs($this->annie)->put('/admin/settings', ['reason' => 'Old form'] + $form)->assertSessionHasNoErrors();
        $this->assertTrue(Setting::get('loan_emails_enabled'));

        $this->actingAs($this->annie)->put('/admin/settings', ['loan_emails_enabled' => '0', 'reason' => 'SMTP down'] + $form)->assertSessionHasNoErrors();
        $this->assertFalse(Setting::get('loan_emails_enabled'));
        $log = AuditLog::where('action', 'settings.updated')->latest('id')->firstOrFail();
        $this->assertSame('SMTP down', $log->reason);
        $this->assertFalse($log->new_values['loan_emails_enabled']);

        $this->actingAs($this->annie)->put('/admin/settings', ['loan_emails_enabled' => '1', 'reason' => 'Back'] + $form)->assertSessionHasNoErrors();
        $this->assertTrue(Setting::get('loan_emails_enabled'));

        $this->actingAs($this->annie)->get('/admin/settings')->assertOk()->assertSee('Asset loans')->assertSee('annie@bluedale.com.my');
    }

    public function test_settings_defaults(): void
    {
        $this->assertSame(7, Setting::get('loan_review_link_days'));
        $this->assertSame(1, Setting::get('loan_due_soon_days'));
        $this->assertSame(3, Setting::get('loan_overdue_reminder_interval_days'));
        $this->assertSame(5, Setting::get('loan_overdue_reminder_max'));
        $this->assertTrue(Setting::get('loan_email_approval_enabled'));
        $this->assertSame(8, Setting::get('password_min_length'));
        $this->assertSame(['annie@bluedale.com.my', 'lyndon@bluedale.com.my', 'chang@bluedale.com.my', 'gilangeko70@gmail.com'],
            LoanService::emailList(Setting::get('loan_notify_emails')));
    }

    public function test_mail_failure_never_breaks_a_request(): void
    {
        $this->instance(\Illuminate\Contracts\Notifications\Dispatcher::class, new class
        {
            public function __call($m, $a)
            {
                throw new \RuntimeException('queue down');
            }
        });
        \Illuminate\Support\Facades\Notification::swap(app(\Illuminate\Contracts\Notifications\Dispatcher::class));

        $this->borrow($this->staff, ['L01'])->assertSessionHasNoErrors();
        $req = $this->lastRequest();
        $this->actingAs($this->annie)->post(route('admin.loan-requests.reject', $req), ['reason' => 'x'])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $req->fresh()->status);
    }
}
