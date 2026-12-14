<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;
use App\Notifications\LoanUpdate;
use App\Services\LoanService;
use Carbon\Carbon;
use Database\Seeders\AssetSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** "Today" is Thursday 2026-12-03. */
class AssetLoanTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, AssetSeeder::class]);
        Notification::fake();
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->staff = User::factory()->create()->assignRole('Employee');
        $this->approver = User::factory()->create()->assignRole('HR Admin');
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

    private function borrow(User $user, array $codes, string $from, string $to)
    {
        return $this->actingAs($user)->post('/borrow', [
            'asset_ids' => array_map(fn ($c) => $this->asset($c)->id, $codes), 'date_out' => $from, 'expected_return' => $to,
        ]);
    }

    /** A loan row straight in the DB (for past dates the form would refuse). */
    private function loan(User $user, string $code, string $from, string $to, string $status = 'approved'): Loan
    {
        $request = LoanRequest::create(['user_id' => $user->id, 'status' => $status === 'pending' ? 'pending' : 'approved']);

        return $request->loans()->create(['asset_id' => $this->asset($code)->id, 'user_id' => $user->id,
            'date_out' => $from, 'expected_return' => $to, 'status' => $status]);
    }

    // ---------- seed ----------

    public function test_seed_keeps_asset_numbers_as_strings_and_categories(): void
    {
        $this->assertSame(19, Asset::count());
        $this->assertSame(['Camera', 'Laptop', 'Phone'], Category::orderBy('name')->pluck('name')->all());
        $this->assertSame('1116622919', $this->asset('P05')->asset_number);
        $this->assertSame('Battery, SIM Card, Charger', $this->asset('C02')->name);
        $this->assertNull($this->asset('C01')->location);
    }

    // ---------- borrowing + clash ----------

    public function test_borrow_creates_one_request_with_a_loan_per_asset_and_notifies(): void
    {
        $this->borrow($this->staff, ['L01', 'C01'], '2026-12-05', '2026-12-08')->assertRedirect('/my-loans')->assertSessionHasNoErrors();

        $request = LoanRequest::sole();
        $this->assertSame('pending', $request->status);
        $this->assertSame(2, $request->loans()->where('status', 'pending')->count());
        Notification::assertSentTo($this->approver, LoanUpdate::class, fn ($n) => $n->kind === 'submitted' && $n->loans->count() === 2);
        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'received');
        Notification::assertNotSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'submitted');
    }

    public function test_date_validation(): void
    {
        $this->borrow($this->staff, ['L01'], '2026-12-02', '2026-12-04')->assertSessionHasErrors('date_out');
        $this->borrow($this->staff, ['L01'], '2026-12-06', '2026-12-05')->assertSessionHasErrors('expected_return');
        $this->borrow($this->staff, ['L01'], '2026-12-03', '2026-12-03')->assertSessionHasNoErrors(); // same day is fine
    }

    public function test_clash_check_names_the_taken_dates(): void
    {
        $other = User::factory()->create();
        $this->loan($other, 'L01', '2026-12-05', '2026-12-10', 'pending');

        $this->borrow($this->staff, ['L01'], '2026-12-10', '2026-12-12')
            ->assertSessionHasErrors(['asset_ids' => 'L01 Lenovo Y50 is already booked: 05 Dec 2026 to 10 Dec 2026.']);
        $this->borrow($this->staff, ['L01'], '2026-12-04', '2026-12-05')->assertSessionHasErrors('asset_ids');
        $this->borrow($this->staff, ['L01'], '2026-12-11', '2026-12-12')->assertSessionHasNoErrors(); // touching, not overlapping
        $this->assertSame(2, Loan::count());
    }

    public function test_rejected_cancelled_and_returned_loans_do_not_clash(): void
    {
        $other = User::factory()->create();
        foreach (['rejected', 'cancelled', 'returned'] as $status) {
            $this->loan($other, 'L01', '2026-12-05', '2026-12-10', $status);
        }

        $this->borrow($this->staff, ['L01'], '2026-12-06', '2026-12-07')->assertSessionHasNoErrors();
    }

    public function test_an_overdue_unreturned_asset_cannot_be_booked(): void
    {
        $this->loan(User::factory()->create(), 'L01', '2026-11-20', '2026-11-30');

        $this->borrow($this->staff, ['L01'], '2026-12-20', '2026-12-21')->assertSessionHasErrors('asset_ids');
    }

    public function test_inactive_assets_cannot_be_borrowed(): void
    {
        $this->asset('L01')->update(['is_active' => false]);

        $this->borrow($this->staff, ['L01'], '2026-12-05', '2026-12-06')->assertSessionHasErrors('asset_ids.0');
        $this->actingAs($this->staff)->get('/assets')->assertOk()->assertDontSee('Lenovo Y50');
    }

    // ---------- 3 at a time ----------

    public function test_more_than_three_in_one_request_is_refused(): void
    {
        $this->borrow($this->staff, ['L01', 'L02', 'L03', 'L04'], '2026-12-05', '2026-12-06')
            ->assertSessionHasErrors(['asset_ids' => 'You can only borrow 3 items at the same time.']);
    }

    public function test_limit_counts_overlapping_pending_and_approved_loans(): void
    {
        $this->loan($this->staff, 'L01', '2026-12-04', '2026-12-10');
        $this->loan($this->staff, 'L02', '2026-12-08', '2026-12-09', 'pending');

        // 12-08..12-09 already has 2 held: one more is fine, two more is not.
        $this->borrow($this->staff, ['C01', 'C02'], '2026-12-09', '2026-12-12')
            ->assertSessionHasErrors(['asset_ids' => 'You can only borrow 3 items at the same time.']);
        $this->borrow($this->staff, ['C01'], '2026-12-09', '2026-12-12')->assertSessionHasNoErrors();
    }

    public function test_limit_allows_non_overlapping_ranges(): void
    {
        $this->loan($this->staff, 'L01', '2026-12-04', '2026-12-06');
        $this->loan($this->staff, 'L02', '2026-12-04', '2026-12-06');
        $this->loan($this->staff, 'L03', '2026-12-04', '2026-12-06');

        $this->borrow($this->staff, ['C01', 'C02', 'C03'], '2026-12-07', '2026-12-09')->assertSessionHasNoErrors();
        $this->borrow($this->staff, ['C04'], '2026-12-06', '2026-12-06')->assertSessionHasErrors('asset_ids');
    }

    public function test_limit_ignores_loans_that_never_overlap_on_the_same_day(): void
    {
        // Two short loans inside the range that don't overlap each other: max 1 held + 2 new = 3.
        $this->loan($this->staff, 'L01', '2026-12-05', '2026-12-06');
        $this->loan($this->staff, 'L02', '2026-12-08', '2026-12-09');

        $this->borrow($this->staff, ['C01', 'C02'], '2026-12-04', '2026-12-10')->assertSessionHasNoErrors();
    }

    public function test_returned_and_cancelled_loans_free_the_limit(): void
    {
        $this->loan($this->staff, 'L01', '2026-12-01', '2026-12-10', 'returned');
        $this->loan($this->staff, 'L02', '2026-12-04', '2026-12-10', 'cancelled');
        $this->loan($this->staff, 'L03', '2026-12-04', '2026-12-10', 'rejected');

        $this->borrow($this->staff, ['C01', 'C02', 'C03'], '2026-12-04', '2026-12-06')->assertSessionHasNoErrors();
    }

    public function test_limit_comes_from_config(): void
    {
        config(['loans.max_items_per_user' => 1]);
        $this->loan($this->staff, 'L01', '2026-12-04', '2026-12-06');

        $this->borrow($this->staff, ['C01'], '2026-12-05', '2026-12-05')
            ->assertSessionHasErrors(['asset_ids' => 'You can only borrow 1 items at the same time.']);
    }

    // ---------- approval ----------

    public function test_approve_sets_every_loan_approved_and_notifies(): void
    {
        $this->borrow($this->staff, ['L01', 'C01'], '2026-12-05', '2026-12-08');
        $request = LoanRequest::sole();

        $this->actingAs($this->approver)->post("/admin/loan-requests/{$request->id}/approve")->assertSessionHasNoErrors();

        $this->assertSame('approved', $request->fresh()->status);
        $this->assertSame($this->approver->id, $request->fresh()->decided_by);
        $this->assertSame(2, $request->loans()->where('status', 'approved')->count());
        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'approved');
    }

    public function test_approval_rechecks_clashes(): void
    {
        $a = $this->loan($this->staff, 'L01', '2026-12-05', '2026-12-08', 'pending');
        $b = $this->loan(User::factory()->create(), 'L01', '2026-12-07', '2026-12-09', 'pending'); // slipped in, e.g. a race

        $this->actingAs($this->approver)->post("/admin/loan-requests/{$a->loan_request_id}/approve")->assertSessionHasErrors('asset_ids');

        $b->loanRequest->update(['status' => 'rejected']);
        $b->update(['status' => 'rejected']);
        $this->actingAs($this->approver)->post("/admin/loan-requests/{$a->loan_request_id}/approve")->assertSessionHasNoErrors();
        $this->assertSame('approved', $a->fresh()->status);
    }

    public function test_reject_and_no_double_decision(): void
    {
        $loan = $this->loan($this->staff, 'L01', '2026-12-05', '2026-12-08', 'pending');

        $this->actingAs($this->approver)->post("/admin/loan-requests/{$loan->loan_request_id}/reject");
        $this->assertSame('rejected', $loan->fresh()->status);
        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'rejected');

        $this->actingAs($this->approver)->post("/admin/loan-requests/{$loan->loan_request_id}/approve")->assertSessionHasErrors('request');
    }

    public function test_staff_cannot_reach_approver_or_admin_pages(): void
    {
        $loan = $this->loan($this->staff, 'L01', '2026-12-05', '2026-12-08', 'pending');

        $this->actingAs($this->staff)->post("/admin/loan-requests/{$loan->loan_request_id}/approve")->assertForbidden();
        foreach (['/admin/loan-requests', '/admin/loans', '/admin/asset-dashboard', '/admin/assets', '/admin/categories'] as $url) {
            $this->actingAs($this->staff)->get($url)->assertForbidden();
        }
        $this->actingAs(User::factory()->create()->assignRole('Management'))->get('/admin/loan-requests')->assertForbidden();
    }

    public function test_pages_render(): void
    {
        $admin = User::factory()->create()->assignRole('Super Admin');
        $this->loan($this->staff, 'L01', '2026-11-20', '2026-11-30'); // overdue
        $this->loan($this->staff, 'C01', '2026-12-10', '2026-12-12'); // booked ahead

        $this->actingAs($this->staff)->get('/assets')->assertOk()->assertSee('Overdue')->assertSee('Booked ahead')->assertSee('Available');
        $this->actingAs($this->staff)->get('/assets/'.$this->asset('L01')->id)->assertOk()->assertSee('not returned yet');
        $this->actingAs($this->staff)->get('/borrow')->assertOk();
        $this->actingAs($this->staff)->get('/my-loans')->assertOk()->assertSee('Lenovo Y50');
        foreach (['/admin/assets-loans', '/admin/assets-loans?status=overdue', '/admin/assets', '/admin/assets/create',
            '/admin/assets/'.$this->asset('L01')->id.'/edit', '/admin/assets/import', '/admin/categories', '/dashboard'] as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }
        $this->actingAs($admin)->get('/admin/assets-loans')->assertSee('3d late');
    }

    public function test_export_downloads_csv(): void
    {
        $this->loan($this->staff, 'L01', '2026-12-01', '2026-12-02');

        $this->actingAs($this->approver)->get('/admin/loans/export?format=csv')->assertOk()->assertDownload();
    }

    // ---------- returning, cancelling, late ----------

    public function test_return_defaults_to_today_and_notifies(): void
    {
        $loan = $this->loan($this->staff, 'L01', '2026-12-01', '2026-12-05');

        // The borrower reports it; it is not returned until an approver confirms.
        $this->actingAs($this->staff)->post("/loans/{$loan->id}/return")->assertSessionHasNoErrors();
        $loan->refresh();
        $this->assertSame('approved', $loan->status);
        $this->assertTrue($loan->returnRequested());
        $this->assertSame('return_requested', $loan->displayStatus());
        Notification::assertSentTo($this->approver, LoanUpdate::class, fn ($n) => $n->kind === 'return_requested');
        Notification::assertNotSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'returned');
        $this->actingAs($this->staff)->post("/loans/{$loan->id}/return")->assertSessionHasErrors('loan'); // reported once

        $this->flushSession();
        $this->actingAs($this->approver)->post("/loans/{$loan->id}/return")->assertSessionHasNoErrors();
        $loan->refresh();
        $this->assertSame('returned', $loan->status);
        $this->assertSame('2026-12-03', $loan->returned_on->toDateString());
        $this->assertFalse($loan->isLate());
        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'returned');
    }

    public function test_return_date_can_be_set_and_is_checked(): void
    {
        $loan = $this->loan($this->staff, 'L01', '2026-12-01', '2026-12-05');

        $this->actingAs($this->staff)->post("/loans/{$loan->id}/return", ['returned_on' => '2026-11-30'])->assertSessionHasErrors('returned_on');
        $this->actingAs($this->staff)->post("/loans/{$loan->id}/return", ['returned_on' => '2026-12-04'])->assertSessionHasErrors('returned_on');
        $this->actingAs($this->staff)->post("/loans/{$loan->id}/return", ['returned_on' => '2026-12-02'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-02', $loan->fresh()->returned_on->toDateString());
    }

    public function test_only_owner_or_approver_can_return(): void
    {
        $loan = $this->loan($this->staff, 'L01', '2026-12-01', '2026-12-05');

        $this->actingAs(User::factory()->create()->assignRole('Employee'))->post("/loans/{$loan->id}/return")->assertForbidden();
        $this->actingAs($this->approver)->post("/loans/{$loan->id}/return")->assertSessionHasNoErrors();
        $this->assertSame('returned', $loan->fresh()->status);
    }

    public function test_a_booking_not_started_cannot_be_returned_but_can_be_cancelled(): void
    {
        $loan = $this->loan($this->staff, 'L01', '2026-12-10', '2026-12-12');

        $this->actingAs($this->staff)->post("/loans/{$loan->id}/return")->assertSessionHasErrors('loan');
        $this->actingAs($this->staff)->post("/loans/{$loan->id}/cancel")->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $loan->fresh()->status);
        $this->assertSame('cancelled', $loan->loanRequest->fresh()->status); // its only item
    }

    public function test_a_started_loan_cannot_be_cancelled(): void
    {
        $loan = $this->loan($this->staff, 'L01', '2026-12-03', '2026-12-05');

        $this->actingAs($this->staff)->post("/loans/{$loan->id}/cancel")->assertSessionHasErrors('loan');
        $this->assertSame('approved', $loan->fresh()->status);
    }

    public function test_cancelling_one_item_keeps_the_rest_of_the_request(): void
    {
        $this->borrow($this->staff, ['L01', 'C01'], '2026-12-05', '2026-12-08');
        $loan = Loan::first();

        $this->actingAs($this->staff)->post("/loans/{$loan->id}/cancel");

        $this->assertSame('pending', LoanRequest::sole()->status);
        $this->assertSame(1, Loan::where('status', 'pending')->count());
    }

    public function test_late_return_is_flagged(): void
    {
        $loan = $this->loan($this->staff, 'L01', '2026-11-25', '2026-11-30');

        $this->actingAs($this->staff)->post("/loans/{$loan->id}/return");
        $this->flushSession();
        $this->actingAs($this->approver)->post("/loans/{$loan->id}/return"); // approver confirms the reported date

        $loan->refresh();
        $this->assertSame('returned', $loan->status);
        $this->assertTrue($loan->isLate());
        $this->assertSame(3, $loan->daysLate());
        $this->assertSame('late', $loan->displayStatus());
        $this->flushSession();
        $this->actingAs($this->staff)->get('/my-loans')->assertSee('3 day(s) late');
        $this->flushSession();
        $this->actingAs($this->approver)->get('/admin/assets-loans?status=late')->assertSee('Lenovo Y50');
    }

    // ---------- asset status ----------

    public function test_asset_status_is_calculated(): void
    {
        $this->loan($this->staff, 'L01', '2026-12-01', '2026-12-05');
        $this->loan($this->staff, 'L02', '2026-12-10', '2026-12-12');
        $this->loan($this->staff, 'L03', '2026-11-20', '2026-12-02');
        $this->loan($this->staff, 'L04', '2026-12-01', '2026-12-05', 'pending');

        $status = fn ($code) => $this->asset($code)->load('approvedLoans')->status();
        $this->assertSame('borrowed', $status('L01'));
        $this->assertSame('reserved', $status('L02'));
        $this->assertSame('overdue', $status('L03'));
        $this->assertSame('available', $status('L04'));
    }

    // ---------- admin stock ----------

    public function test_admin_adds_edits_and_deletes_assets(): void
    {
        $admin = User::factory()->create()->assignRole('HR Admin');
        $laptop = Category::where('name', 'Laptop')->value('id');

        $this->actingAs($admin)->post('/admin/assets', ['code' => 'l07', 'category_id' => $laptop, 'name' => 'ThinkPad', 'asset_number' => '0123', 'is_active' => '1'])
            ->assertSessionHasNoErrors();
        $asset = $this->asset('L07');
        $this->assertSame('0123', $asset->asset_number);

        $this->actingAs($admin)->post('/admin/assets', ['code' => 'L07', 'category_id' => $laptop, 'name' => 'Dup'])->assertSessionHasErrors('code');
        $this->actingAs($admin)->put("/admin/assets/{$asset->id}", ['code' => 'L07', 'category_id' => $laptop, 'name' => 'ThinkPad X1'])->assertSessionHasNoErrors();
        $this->assertFalse($asset->fresh()->is_active); // unchecked box = deactivate

        $this->actingAs($admin)->delete("/admin/assets/{$asset->id}");
        $this->assertModelMissing($asset);
    }

    public function test_asset_with_history_is_deactivated_not_deleted(): void
    {
        $admin = User::factory()->create()->assignRole('Super Admin');
        $this->loan($this->staff, 'L01', '2026-11-01', '2026-11-02', 'returned');

        $this->actingAs($admin)->delete('/admin/assets/'.$this->asset('L01')->id)->assertSessionHas('status');

        $this->assertFalse($this->asset('L01')->is_active);
    }

    public function test_admin_adds_and_renames_categories(): void
    {
        $admin = User::factory()->create()->assignRole('Super Admin');

        $this->actingAs($admin)->post('/admin/categories', ['name' => 'Projector'])->assertSessionHasNoErrors();
        $this->actingAs($admin)->post('/admin/categories', ['name' => 'Projector'])->assertSessionHasErrors('name');
        $cat = Category::where('name', 'Projector')->first();
        $this->actingAs($admin)->put("/admin/categories/{$cat->id}", ['name' => 'Projectors'])->assertSessionHasNoErrors();
        $this->assertSame('Projectors', $cat->fresh()->name);
    }

    public function test_csv_import_creates_updates_and_reports_errors(): void
    {
        $admin = User::factory()->create()->assignRole('Super Admin');
        $csv = "\xEF\xBB\xBFcode,category,name,location,asset_number\n"
            ."L01,Laptop,Lenovo Y50 (renamed),Store room,\n"
            ."T01,Tablet,iPad,,0172704319\n"
            .",Laptop,No code,,\n"
            ."T02,,No category,,\n";
        $file = UploadedFile::fake()->createWithContent('assets.csv', $csv);

        $this->actingAs($admin)->post('/admin/assets/import', ['file' => $file])->assertRedirect('/admin/assets/import')
            ->assertSessionHas('result', fn ($r) => $r['created'] === 1 && $r['updated'] === 1 && array_keys($r['errors']) === ['Row 4', 'Row 5']);

        $this->assertSame('Lenovo Y50 (renamed)', $this->asset('L01')->name);
        $this->assertSame('Store room', $this->asset('L01')->location);
        $this->assertSame('0172704319', $this->asset('T01')->asset_number);
        $this->assertSame('Tablet', $this->asset('T01')->category->name);
        $this->actingAs($admin)->get('/admin/assets/import')->assertOk();
    }

    public function test_csv_import_rejects_a_bad_header(): void
    {
        $admin = User::factory()->create()->assignRole('Super Admin');
        $file = UploadedFile::fake()->createWithContent('assets.csv', "foo,bar\n1,2\n");

        $this->actingAs($admin)->post('/admin/assets/import', ['file' => $file])
            ->assertSessionHas('result', fn ($r) => isset($r['errors']['Header']) && $r['created'] === 0);
    }

    // ---------- reminders ----------

    public function test_reminders_are_sent_once_per_loan_per_day(): void
    {
        $tomorrow = $this->loan($this->staff, 'L01', '2026-12-01', '2026-12-04');
        $today = $this->loan($this->staff, 'L02', '2026-12-01', '2026-12-03');
        $overdue = $this->loan($this->staff, 'L03', '2026-11-20', '2026-11-30');
        $this->loan($this->staff, 'L04', '2026-12-01', '2026-12-10'); // not due yet
        $this->loan($this->staff, 'L05', '2026-11-20', '2026-11-30', 'returned');

        $this->artisan('loans:remind')->expectsOutputToContain('Reminders sent: 3. Items in overdue digest: 1.')->assertSuccessful();

        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'due_tomorrow' && $n->loans->first()->is($tomorrow));
        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'due_today' && $n->loans->first()->is($today));
        Notification::assertSentTo($this->staff, LoanUpdate::class, fn ($n) => $n->kind === 'overdue' && $n->loans->first()->is($overdue));
        Notification::assertSentTo($this->approver, LoanUpdate::class, fn ($n) => $n->kind === 'digest' && $n->loans->count() === 1);
        Notification::assertSentTimes(LoanUpdate::class, 4);

        // Second run the same day: nothing new.
        $this->artisan('loans:remind')->expectsOutputToContain('Reminders sent: 0. Items in overdue digest: 0.');
        Notification::assertSentTimes(LoanUpdate::class, 4);

        // Next day: L01 is due today, L02 is overdue for the first time; L03 waits (overdue reminders every 3 days by default).
        Carbon::setTestNow('2026-12-04 09:00:00');
        $this->assertSame(2, app(LoanService::class)->sendReminders()[0]);
    }

    public function test_reminder_mail_renders_with_days_late(): void
    {
        $loan = $this->loan($this->staff, 'L03', '2026-11-20', '2026-11-30')->load('asset', 'user');

        $html = (string) (new LoanUpdate('overdue', $loan->newCollection([$loan])))->toMail($this->staff)->render();

        $this->assertStringContainsString('3 day(s) late', $html);
        $this->assertStringContainsString(route('loans.mine'), $html);
    }

    public function test_schedule_runs_reminders_at_nine(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'loans:remind'));

        $this->assertSame('0 9 * * *', $event->expression);
        $this->assertSame('Asia/Kuala_Lumpur', (string) $event->timezone);
    }
}
