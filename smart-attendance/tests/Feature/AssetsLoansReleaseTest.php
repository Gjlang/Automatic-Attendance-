<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Category;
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
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Assets & Loans release: extra approval recipients, full stock table, borrower emails, idempotency, approve from
 * the email without login, the combined page + old URLs, Back button, show-password toggle, asset price.
 * "Today" is Thursday 2026-12-03 (seeded stock: Camera 7, Laptop 6, Phone 6).
 */
class AssetsLoansReleaseTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $annie;

    private User $hr;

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

    private function borrow(array $codes, string $from = '2026-12-07', string $to = '2026-12-08')
    {
        return $this->actingAs($this->staff)->post('/borrow', [
            'asset_ids' => array_map(fn ($c) => $this->asset($c)->id, $codes), 'date_out' => $from, 'expected_return' => $to,
        ]);
    }

    private function lastRequest(): LoanRequest
    {
        return LoanRequest::latest('id')->firstOrFail();
    }

    /** Addresses that got a "submitted" email without an account. */
    private function onDemand(): array
    {
        return collect(Notification::sentNotifications()[AnonymousNotifiable::class] ?? [])->flatten(1)->flatten(1)
            ->map(fn ($sent) => $sent['notifiable']->routes['mail'])->sort()->values()->all();
    }

    private function decideUrl(LoanRequest $req, string $email, int $days = 7): string
    {
        return URL::temporarySignedRoute('loan-requests.email-decision', now()->addDays($days), ['loanRequest' => $req->id, 'email' => $email], absolute: false);
    }

    // ---------- Task 2: recipients ----------

    public function test_request_email_goes_to_annie_and_each_extra_address_once(): void
    {
        $this->borrow(['L01'])->assertSessionHasNoErrors();

        // Annie: as a user (in-app + mail). The other three: on-demand, mail only. annie@ is on both lists: one email.
        Notification::assertSentTo($this->annie, LoanUpdate::class, fn ($n) => $n->kind === 'submitted');
        Notification::assertNotSentTo($this->hr, LoanUpdate::class, fn ($n) => $n->kind === 'submitted');
        $this->assertSame(['chang@bluedale.com.my', 'gilangeko70@gmail.com', 'lyndon@bluedale.com.my'], $this->onDemand());
        Notification::assertSentOnDemandTimes(LoanUpdate::class, 3);
        Notification::assertSentOnDemand(LoanUpdate::class, fn ($n, $channels) => $channels === ['mail'] && $n->kind === 'submitted');
    }

    public function test_recipient_list_is_trimmed_lowercased_deduplicated_and_skips_bad_entries(): void
    {
        Setting::put('loan_notify_emails', ' X@Mail.com, x@mail.com ,, ANNIE@bluedale.com.my, not-an-email ');
        $to = app(LoanService::class)->approvalMailTo();

        $this->assertSame(['annie@bluedale.com.my', 'x@mail.com'], array_keys($to));
        $this->assertInstanceOf(User::class, $to['annie@bluedale.com.my']);
        $this->assertInstanceOf(AnonymousNotifiable::class, $to['x@mail.com']);
    }

    public function test_one_failing_address_does_not_block_the_others_or_the_request(): void
    {
        Setting::put('loan_notify_emails', 'a@x.com, b@x.com');
        $real = app(\Illuminate\Contracts\Notifications\Dispatcher::class);
        $this->app->instance(\Illuminate\Contracts\Notifications\Dispatcher::class, new class($real)
        {
            public array $sent = [];

            public function __construct(private $real) {}

            public function send($notifiables, $notification)
            {
                $this->sendNow($notifiables, $notification);
            }

            public function sendNow($notifiables, $notification, ?array $channels = null)
            {
                foreach (\Illuminate\Support\Arr::wrap($notifiables) as $n) {
                    if ($n instanceof AnonymousNotifiable && $n->routes['mail'] === 'a@x.com') {
                        throw new \RuntimeException('SMTP refused a@x.com');
                    }
                    $this->sent[] = $n instanceof AnonymousNotifiable ? $n->routes['mail'] : $n->email;
                }
            }
        });

        $this->borrow(['L01'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, LoanRequest::count());
        $sent = app(\Illuminate\Contracts\Notifications\Dispatcher::class)->sent;
        $this->assertContains('b@x.com', $sent);
        $this->assertContains('annie@bluedale.com.my', $sent);
    }

    public function test_settings_validate_and_normalise_the_extra_addresses(): void
    {
        $form = collect((new \ReflectionMethod(\App\Http\Controllers\Admin\SettingController::class, 'rules'))
            ->invoke(new \App\Http\Controllers\Admin\SettingController))->keys()->mapWithKeys(fn ($k) => [$k => Setting::get($k)])->all();

        $this->actingAs($this->annie)->put('/admin/settings', ['loan_notify_emails' => 'ok@x.com, broken@'] + $form + ['reason' => 'test'])
            ->assertSessionHasErrors('loan_notify_emails');
        $this->actingAs($this->annie)->put('/admin/settings', ['loan_notify_emails' => ' B@x.com, b@x.com, c@x.com '] + $form + ['reason' => 'test'])
            ->assertSessionHasNoErrors();
        $this->assertSame('b@x.com, c@x.com', Setting::get('loan_notify_emails'));
        $this->actingAs($this->staff)->put('/admin/settings', ['loan_notify_emails' => 'z@x.com'] + $form + ['reason' => 'x'])->assertForbidden();
    }

    // ---------- Task 3: full stock table ----------

    public function test_approval_email_has_request_details_and_the_full_stock_table(): void
    {
        $this->asset('L01')->update(['price' => 3500]);
        // Another person's approved Laptop and pending Camera on the same dates.
        $other = User::factory()->create()->assignRole('Employee');
        foreach ([['L02', 'approved'], ['C01', 'pending']] as [$code, $status]) {
            LoanRequest::create(['user_id' => $other->id, 'status' => $status])->loans()->create(['asset_id' => $this->asset($code)->id,
                'user_id' => $other->id, 'date_out' => '2026-12-07', 'expected_return' => '2026-12-08', 'status' => $status]);
        }
        $this->borrow(['L01', 'L03'])->assertSessionHasNoErrors();
        $req = $this->lastRequest();

        $rows = app(LoanService::class)->stockTable(null, null, $req)->keyBy('item');
        $this->assertSame(['Laptop', 'Camera', 'Phone'], $rows->keys()->all()); // lowest "after approval" first
        $this->assertSame([6, 1, 0, 5, 2, 3], [$rows['Laptop']['total'], $rows['Laptop']['on_loan'], $rows['Laptop']['pending'],
            $rows['Laptop']['available'], $rows['Laptop']['requested'], $rows['Laptop']['after']]);
        $this->assertSame([7, 0, 1, 6, 0, 6], [$rows['Camera']['total'], $rows['Camera']['on_loan'], $rows['Camera']['pending'],
            $rows['Camera']['available'], $rows['Camera']['requested'], $rows['Camera']['after']]);
        $this->assertSame('RM 3,500.00', $rows['Laptop']['price']);

        $sent = Notification::sent($this->annie, LoanUpdate::class)->first(fn ($n) => $n->kind === 'submitted');
        $message = $sent->toMail($this->annie);
        $html = (string) $message->render();
        foreach (['Borrower Bee', 'Quantity: 2 item(s)', 'Mon 07 Dec 2026', 'L01', 'RM 3,500.00', '▶ Laptop', 'Camera', 'Phone',
            'After approval', 'Approve or reject (no login needed)', 'review in the app'] as $text) {
            $this->assertStringContainsString($text, $html, $text);
        }
        $this->assertStringContainsString('<table', $html);
        // Plain-text alternative is rendered from the same markdown.
        $text = (string) app(\Illuminate\Mail\Markdown::class)->renderText($message->markdown, $message->data());
        $this->assertStringContainsString('Phone', $text);
        $this->assertStringNotContainsString('<table', $text);
    }

    public function test_stock_table_is_capped_at_100_rows_with_a_more_line_and_flags_low_stock(): void
    {
        foreach (range(1, 105) as $i) {
            $cat = Category::create(['name' => sprintf('Extra %03d', $i)]);
            Asset::create(['code' => "X{$i}", 'category_id' => $cat->id, 'name' => "Extra {$i}", 'is_active' => true]);
        }
        $this->borrow(['L01'])->assertSessionHasNoErrors();
        $req = $this->lastRequest();

        $rows = app(LoanService::class)->stockTable(null, null, $req);
        $this->assertCount(108, $rows);
        $this->assertTrue($rows->firstWhere('item', 'Extra 001')['low']); // 1 free <= loan_low_stock_at (1)
        $this->assertFalse($rows->firstWhere('item', 'Phone')['low']);

        $html = (string) Notification::sent($this->annie, LoanUpdate::class)->first(fn ($n) => $n->kind === 'submitted')->toMail($this->annie)->render();
        $this->assertStringContainsString('+8 more items', $html);
        $this->assertStringContainsString('LOW', $html);
    }

    public function test_stock_is_computed_with_a_fixed_number_of_queries(): void
    {
        $this->borrow(['L01'])->assertSessionHasNoErrors();
        $req = $this->lastRequest();
        $count = function () use ($req) {
            \DB::flushQueryLog();
            \DB::enableQueryLog();
            app(LoanService::class)->stockTable(null, null, $req->fresh());

            return count(\DB::getQueryLog());
        };
        $before = $count();
        foreach (range(1, 20) as $i) {
            Asset::create(['code' => "Y{$i}", 'category_id' => Category::create(['name' => "Cat {$i}"])->id, 'name' => "Y{$i}", 'is_active' => true]);
        }
        $this->assertSame($before, $count());
    }

    // ---------- Task 4: borrower emails + idempotency ----------

    public function test_borrower_gets_waiting_approved_rejected_with_reason_and_overdue_emails(): void
    {
        $this->borrow(['L01'])->assertSessionHasNoErrors();
        $first = $this->lastRequest();
        $received = Notification::sent($this->staff, LoanUpdate::class)->first(fn ($n) => $n->kind === 'received');
        $this->assertStringContainsString('waiting for approval', $received->toMail($this->staff)->subject);

        $this->actingAs($this->annie)->post("/admin/loan-requests/{$first->id}/approve")->assertSessionHasNoErrors();
        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'approved');

        $this->borrow(['C01'])->assertSessionHasNoErrors();
        $second = $this->lastRequest();
        $this->actingAs($this->annie)->post("/admin/loan-requests/{$second->id}/reject", ['reason' => 'Camera is booked for an event']);
        $rejected = Notification::sent($this->staff, LoanUpdate::class)->first(fn ($n) => $n->kind === 'rejected');
        $this->assertStringContainsString('Camera is booked for an event', (string) $rejected->toMail($this->staff)->render());

        Loan::where('loan_request_id', $first->id)->update(['date_out' => '2026-11-20', 'expected_return' => '2026-11-30']);
        $this->artisan('loans:remind')->assertSuccessful();
        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'overdue');
    }

    public function test_reminder_rerun_after_a_crash_does_not_mail_twice(): void
    {
        $loan = LoanRequest::create(['user_id' => $this->staff->id, 'status' => 'approved'])->loans()->create([
            'asset_id' => $this->asset('L01')->id, 'user_id' => $this->staff->id, 'date_out' => '2026-11-20', 'expected_return' => '2026-11-30', 'status' => 'approved']);

        app(LoanService::class)->sendReminders();
        // Simulate a crash after queueing but before the loan was saved: the guard still holds.
        $loan->forceFill(['last_reminder_at' => null, 'overdue_reminders_sent' => 0])->save();
        app(LoanService::class)->sendReminders();

        $this->assertCount(1, Notification::sent($this->staff, LoanUpdate::class)->filter(fn ($n) => $n->kind === 'overdue'));
    }

    public function test_same_request_never_announced_twice(): void
    {
        $this->borrow(['L01'])->assertSessionHasNoErrors();
        $req = $this->lastRequest();
        $notify = new \ReflectionMethod(LoanService::class, 'notifyOnce');
        $notify->invoke(app(LoanService::class), "submitted:{$req->id}:annie@bluedale.com.my", $this->annie, new LoanUpdate('submitted', $req->loans));

        $this->assertCount(1, Notification::sent($this->annie, LoanUpdate::class)->filter(fn ($n) => $n->kind === 'submitted'));
    }

    public function test_notification_is_queued_after_commit(): void
    {
        $this->assertTrue((new LoanUpdate('approved', new Collection))->afterCommit);
    }

    public function test_job_queued_by_the_old_version_without_stock_still_runs(): void
    {
        // Old payload: no "stock" property at all (the uninitialised typed property bug). This is what unserialize() does.
        $restored = (new \ReflectionClass(LoanUpdate::class))->newInstanceWithoutConstructor();
        $restored->__unserialize(['kind' => 'received', 'loans' => new Collection]);

        $this->assertSame([], $restored->stock);
        $this->assertTrue($restored->shouldSend($this->staff, 'mail'));
        $this->assertFalse((new LoanUpdate)->shouldSend($this->staff, 'mail')); // no kind at all: skipped, no crash
    }

    // ---------- Approve / reject from the email without login ----------

    public function test_extra_address_approves_from_the_email_without_login(): void
    {
        $this->borrow(['L01'])->assertSessionHasNoErrors();
        $req = $this->lastRequest();
        $url = $this->decideUrl($req, 'lyndon@bluedale.com.my');

        // Opening the link (e.g. a mail scanner) changes nothing.
        $this->get($url)->assertOk()->assertSee('Approve request')->assertSee('lyndon@bluedale.com.my');
        $this->assertSame('pending', $req->fresh()->status);

        $this->post($url, ['decision' => 'approve'])->assertRedirect();
        $this->assertSame('approved', $req->fresh()->status);
        $this->assertNull($req->fresh()->decided_by);
        $this->assertSame('lyndon@bluedale.com.my', AuditLog::where('action', 'loan.approved')->latest('id')->first()->new_values['via_email_link']);
        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'approved');

        // Works once.
        $this->post($url, ['decision' => 'reject'])->assertSessionHasErrors('request');
        $this->assertSame('approved', $req->fresh()->status);
    }

    public function test_super_admin_rejects_from_the_email_and_is_recorded_as_decider(): void
    {
        $this->borrow(['L01'])->assertSessionHasNoErrors();
        $req = $this->lastRequest();

        $this->post($this->decideUrl($req, 'annie@bluedale.com.my'), ['decision' => 'reject', 'reason' => 'Not this week'])->assertRedirect();
        $this->assertSame(['rejected', $this->annie->id, 'Not this week'], [$req->fresh()->status, $req->fresh()->decided_by, $req->fresh()->rejection_reason]);
    }

    public function test_email_decision_link_is_refused_when_tampered_expired_removed_or_switched_off(): void
    {
        $this->borrow(['L01'])->assertSessionHasNoErrors();
        $req = $this->lastRequest();
        $url = $this->decideUrl($req, 'chang@bluedale.com.my', 1);

        $this->get(str_replace('chang%40', 'evil%40', $url))->assertForbidden();
        $this->post($this->decideUrl($req, 'someone@else.com'), ['decision' => 'approve'])->assertForbidden(); // validly signed, not a recipient

        Setting::put('loan_email_approval_enabled', false);
        $this->post($url, ['decision' => 'approve'])->assertForbidden();
        Setting::put('loan_email_approval_enabled', true);

        Setting::put('loan_notify_emails', 'lyndon@bluedale.com.my'); // chang removed from Settings
        $this->post($url, ['decision' => 'approve'])->assertForbidden();
        Setting::put('loan_notify_emails', 'chang@bluedale.com.my');

        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->post($url, ['decision' => 'approve'])->assertForbidden();
        $this->assertSame('pending', $req->fresh()->status);
    }

    public function test_email_has_no_login_button_only_when_the_switch_is_on(): void
    {
        $this->borrow(['L01'])->assertSessionHasNoErrors();
        $sent = Notification::sent($this->annie, LoanUpdate::class)->first(fn ($n) => $n->kind === 'submitted');
        $this->assertStringContainsString('/email-decision?email=annie%40bluedale.com.my', (string) $sent->toMail($this->annie)->render());

        Setting::put('loan_email_approval_enabled', false);
        $html = (string) $sent->toMail($this->annie)->render();
        $this->assertStringNotContainsString('email-decision', $html);
        $this->assertStringContainsString('Review request', $html);
    }

    // ---------- Task 5: one page, old URLs ----------

    public function test_old_urls_redirect_to_the_combined_page_with_query_and_section(): void
    {
        $this->actingAs($this->hr)->get('/admin/loans?status=overdue&user_id=3')
            ->assertRedirect(route('admin.assets-loans', ['status' => 'overdue', 'user_id' => 3]).'#history');
        $this->actingAs($this->hr)->get('/admin/loan-requests')->assertRedirect(route('admin.assets-loans').'#pending');
        $this->actingAs($this->hr)->get('/admin/asset-dashboard')->assertRedirect(route('admin.assets-loans').'#overview');
    }

    public function test_combined_page_shows_every_section_and_keeps_authorization(): void
    {
        $this->borrow(['L01'])->assertSessionHasNoErrors();
        $this->actingAs($this->hr)->get('/admin/assets-loans')->assertOk()
            ->assertSeeInOrder(['Total items', 'Available', 'On loan', 'Overdue', 'Pending requests', 'Low stock'])
            ->assertSeeInOrder(['Pending requests (1)', 'Active loans', 'Overdue', 'Stock today', 'History'])
            ->assertSee('Borrower Bee')->assertSee('Export Excel')->assertSee('Reject…');

        foreach (['/admin/assets-loans', '/admin/loans', '/admin/loan-requests', '/admin/asset-dashboard'] as $url) {
            $this->actingAs($this->staff)->get($url)->assertForbidden();
            $this->actingAs(User::factory()->create()->assignRole('Management'))->get($url)->assertForbidden();
        }
        auth()->logout();
        $this->get('/admin/assets-loans')->assertRedirect(route('login'));
    }

    public function test_dashboard_menu_has_one_assets_and_loans_entry(): void
    {
        $this->actingAs($this->hr)->get('/dashboard')->assertOk()->assertSee(route('admin.assets-loans'))
            ->assertDontSee('Loan history')->assertDontSee('Asset dashboard');
    }

    // ---------- Task 6 / 7: Back button, show password, price ----------

    public function test_back_button_on_pages_but_not_on_dashboard_or_login(): void
    {
        $this->actingAs($this->hr)->get('/admin/assets-loans')->assertSee('data-testid="back-button"', false);
        $this->actingAs($this->hr)->get('/profile')->assertSee('data-testid="back-button"', false);
        // Fallback for a detail page is its section index.
        $this->borrow(['L01']);
        $this->actingAs($this->hr)->get(route('admin.loan-requests.show', $this->lastRequest()))
            ->assertSee('href="'.route('admin.loan-requests.index').'"', false);
        $this->actingAs($this->hr)->get('/dashboard')->assertDontSee('data-testid="back-button"', false);
        auth()->logout();
        $this->get('/login')->assertDontSee('data-testid="back-button"', false);
    }

    public function test_password_fields_have_a_show_toggle(): void
    {
        $this->get('/login')->assertOk()->assertSee('Show password')->assertSee(":type=\"show ? 'text' : 'password'\"", false);
    }

    public function test_asset_price_is_saved_and_shown_on_the_page(): void
    {
        $asset = $this->asset('P01');
        $this->actingAs($this->annie)->put("/admin/assets/{$asset->id}", $asset->only(['code', 'category_id', 'name']) + ['is_active' => 1, 'price' => '1299.9'])
            ->assertSessionHasNoErrors();
        $this->assertSame('1299.90', $asset->fresh()->price);
        $this->actingAs($this->annie)->put("/admin/assets/{$asset->id}", $asset->only(['code', 'category_id', 'name']) + ['is_active' => 1, 'price' => '-1'])
            ->assertSessionHasErrors('price');
        $this->actingAs($this->annie)->get('/admin/assets-loans')->assertSee('RM 1,299.90');
    }
}
