<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\LoanUpdate;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Every asset-loan business rule lives here: borrowing, clashes, the per-user limit, approval, returns, reminders. */
class LoanService
{
    /** Settings row holding the date of the last overdue digest (survives a cache clear, unlike the cache). */
    public const DIGEST_MARKER = 'loans_digest_sent_on';

    public function borrow(User $user, array $assetIds, string $dateOut, string $expectedReturn): LoanRequest
    {
        $from = Carbon::parse($dateOut)->startOfDay();
        $to = Carbon::parse($expectedReturn)->startOfDay();
        $assetIds = array_values(array_unique(array_map('intval', $assetIds)));
        $max = (int) config('loans.max_items_per_user');

        if ($from->lt(today())) {
            $this->fail('date_out', 'Date Out cannot be in the past.');
        }
        if ($to->lt($from)) {
            $this->fail('expected_return', 'Expected Return cannot be before Date Out.');
        }
        if ($assetIds === [] || count($assetIds) > $max) {
            $this->fail('asset_ids', "Choose 1 to {$max} assets.");
        }

        $request = DB::transaction(function () use ($user, $assetIds, $from, $to) {
            // Locks: the user row serialises one person's requests (limit), asset rows stop double booking.
            User::whereKey($user->id)->lockForUpdate()->first();
            $assets = Asset::whereIn('id', $assetIds)->orderBy('id')->lockForUpdate()->get();
            if ($assets->count() !== count($assetIds) || $assets->contains(fn (Asset $a) => ! $a->is_active)) {
                $this->fail('asset_ids', 'One of the selected assets is not available for borrowing.');
            }

            $this->assertNoClash($assets, $from, $to);
            $this->assertWithinLimit($user, count($assetIds), $from, $to);

            $request = LoanRequest::create(['user_id' => $user->id, 'status' => 'pending']);
            foreach ($assets as $asset) {
                $request->loans()->create([
                    'asset_id' => $asset->id, 'user_id' => $user->id, 'status' => 'pending',
                    'date_out' => $from, 'expected_return' => $to,
                ]);
            }

            return $request;
        });

        $request->load('loans.asset', 'user');
        ActivityLogger::audit('loan.requested', $request, null, [
            'assets' => $request->loans->pluck('asset.code')->all(), 'date_out' => $from->toDateString(), 'expected_return' => $to->toDateString(),
        ]);
        // One email per address: approvers first (they also get the in-app notice), then the extra addresses.
        // Not to the borrower: nobody decides their own request (an approver who borrows waits for another one).
        foreach ($this->approvalMailTo($user) as $email => $to) {
            $this->notifyOnce("submitted:{$request->id}:{$email}", $to, new LoanUpdate('submitted', $request->loans));
        }
        $this->notifyOnce("received:{$request->id}", $user, new LoanUpdate('received', $request->loans));

        return $request;
    }

    /**
     * Everyone who gets the "new borrow request" email, keyed by lower-case address (so nobody gets it twice):
     * approvalRecipients() (users) + the loan_notify_emails addresses (on-demand, no account needed).
     *
     * @return array<string, User|\Illuminate\Notifications\AnonymousNotifiable>
     */
    public function approvalMailTo(?User $except = null): array
    {
        $to = [];
        foreach ($this->approvalRecipients() as $user) {
            $to[Str::lower($user->email)] = $user;
        }
        if ($except) {
            unset($to[Str::lower($except->email)]);
        }
        foreach (self::emailList(Setting::get('loan_notify_emails')) as $email) {
            if (! isset($to[$email]) && $email !== Str::lower((string) $except?->email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $to[$email] = Notification::route('mail', $email);
            }
        }

        return $to;
    }

    /** $approver null + $viaEmail: decided from the email link by an address with no account (see EmailDecisionController). */
    public function approve(LoanRequest $request, ?User $approver, ?string $viaEmail = null): LoanRequest
    {
        $request = DB::transaction(function () use ($request, $approver, $viaEmail) {
            $request = $this->lockPending($request, $approver, $viaEmail);
            $loans = $request->loans()->where('status', 'pending')->get();
            if ($loans->isEmpty()) {
                $this->fail('request', 'This request has no items left to approve.');
            }
            $assets = Asset::whereIn('id', $loans->pluck('asset_id'))->orderBy('id')->lockForUpdate()->get();
            // Re-check: another request may have been approved for the same dates since this one was made.
            $this->assertNoClash($assets, $loans->first()->date_out, $loans->first()->expected_return, $request->id);

            $request->loans()->where('status', 'pending')->update(['status' => 'approved']);
            $request->update(['status' => 'approved', 'decided_by' => $approver?->id, 'decided_at' => now()]);

            return $request;
        });

        return $this->decided($request, 'approved', $viaEmail);
    }

    /** $reason is optional (max 500 characters, checked by the controller); empty = no reason, as before. */
    public function reject(LoanRequest $request, ?User $approver, ?string $reason = null, ?string $viaEmail = null): LoanRequest
    {
        $reason = trim((string) $reason) ?: null;
        $request = DB::transaction(function () use ($request, $approver, $reason, $viaEmail) {
            $request = $this->lockPending($request, $approver, $viaEmail);
            $request->loans()->where('status', 'pending')->update(['status' => 'rejected']);
            $request->update(['status' => 'rejected', 'decided_by' => $approver?->id, 'decided_at' => now(), 'rejection_reason' => $reason]);

            return $request;
        });

        return $this->decided($request, 'rejected', $viaEmail);
    }

    /** Cancels a booking that has not started (any pending loan, or an approved one with Date Out in the future). */
    public function cancel(Loan $loan): Loan
    {
        $loan = DB::transaction(function () use ($loan) {
            $loan = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();
            if (! $loan->canCancel()) {
                $this->fail('loan', 'Only a booking that has not started yet can be cancelled.');
            }
            $loan->update(['status' => 'cancelled']);

            // Every item cancelled: the whole request is cancelled too.
            if (! $loan->loanRequest->loans()->where('status', '!=', 'cancelled')->exists()) {
                $loan->loanRequest->update(['status' => 'cancelled']);
            }

            return $loan;
        });

        ActivityLogger::audit('loan.cancelled', $loan, ['status' => 'active'], ['status' => 'cancelled']);

        return $loan;
    }

    /**
     * The borrower reports a return. Nothing is "Returned" yet: the approvers (the borrow-request email list) are asked
     * to confirm it, in the app or from the email. $returnedOn defaults to today and must be between Date Out and today.
     */
    public function requestReturn(Loan $loan, ?string $returnedOn = null): Loan
    {
        $loan = DB::transaction(function () use ($loan, $returnedOn) {
            $loan = $this->lockBorrowed($loan);
            if ($loan->returnRequested()) {
                $this->fail('loan', 'You already reported this return. An approver will confirm it.');
            }
            $loan->update(['returned_on' => $this->returnDate($loan, $returnedOn)]);

            return $loan;
        });

        $loan->load('asset', 'user');
        ActivityLogger::audit('loan.return_requested', $loan, null, ['returned_on' => $loan->returned_on->toDateString()]);
        foreach ($this->approvalMailTo($loan->user) as $email => $to) {
            $this->notifyOnce("return_requested:{$loan->id}:".now()->timestamp.":{$email}", $to, new LoanUpdate('return_requested', new Collection([$loan])));
        }

        return $loan;
    }

    /**
     * An approver confirms the item is back (reported by the borrower, or marked directly by the approver).
     * Never by the borrower: $approver (logged in) or $viaEmail (no-login link) must be someone else.
     */
    public function return(Loan $loan, ?string $returnedOn = null, ?User $approver = null, ?string $viaEmail = null): Loan
    {
        $loan = DB::transaction(function () use ($loan, $returnedOn, $approver, $viaEmail) {
            $loan = $this->lockBorrowed($loan);
            $this->refuseOwnLoan($loan, $approver, $viaEmail, 'confirm the return of your own loan');
            $on = $returnedOn ? $this->returnDate($loan, $returnedOn) : ($loan->returned_on ?? today());
            $loan->update(['status' => 'returned', 'returned_on' => $on]);

            return $loan;
        });

        $loan->load('asset', 'user');
        ActivityLogger::audit('loan.returned', $loan, null, ['returned_on' => $loan->returned_on->toDateString(), 'late' => $loan->isLate()]
            + ($viaEmail ? ['via_email_link' => $viaEmail] : []));
        $this->notifyOnce("returned:{$loan->id}", $loan->user, new LoanUpdate('returned', new Collection([$loan])));

        return $loan;
    }

    /** The approver finds the item is not back: the report is cleared, the loan stays on loan, the borrower is told. */
    public function declineReturn(Loan $loan, ?User $approver = null, ?string $viaEmail = null): Loan
    {
        $loan = DB::transaction(function () use ($loan, $approver, $viaEmail) {
            $loan = $this->lockBorrowed($loan);
            $this->refuseOwnLoan($loan, $approver, $viaEmail, 'decide on your own loan');
            if (! $loan->returnRequested()) {
                $this->fail('loan', 'There is no reported return to decline.');
            }
            $loan->update(['returned_on' => null]);

            return $loan;
        });

        $loan->load('asset', 'user');
        ActivityLogger::audit('loan.return_declined', $loan, null, ['status' => 'approved'] + ($viaEmail ? ['via_email_link' => $viaEmail] : []));
        $this->notifyOnce('return_declined:'.$loan->id.':'.now()->timestamp, $loan->user, new LoanUpdate('return_declined', new Collection([$loan])));

        return $loan;
    }

    private function lockBorrowed(Loan $loan): Loan
    {
        $loan = Loan::with('user')->whereKey($loan->id)->lockForUpdate()->firstOrFail();
        if (! $loan->canReturn()) {
            $this->fail('loan', $loan->status === 'returned'
                ? 'This item was already returned.'
                : 'Only a borrowed item can be returned. Cancel a booking that has not started instead.');
        }

        return $loan;
    }

    private function returnDate(Loan $loan, ?string $returnedOn): Carbon
    {
        $on = $returnedOn ? Carbon::parse($returnedOn)->startOfDay() : today();
        if ($on->lt($loan->date_out) || $on->gt(today())) {
            $this->fail('returned_on', 'The return date must be between Date Out and today.');
        }

        return $on;
    }

    private function refuseOwnLoan(Loan $loan, ?User $approver, ?string $viaEmail, string $what): void
    {
        if (($approver && (int) $approver->id === (int) $loan->user_id)
            || ($viaEmail && Str::lower($viaEmail) === Str::lower((string) $loan->user?->email))) {
            $this->fail('loan', "You cannot {$what}. Another approver must do it.");
        }
    }

    /**
     * Daily (loans:remind): due-soon (loan_due_soon_days ahead; 1 = "due tomorrow"), due today and overdue reminders,
     * at most one per loan per day (last_reminder_at). Overdue ones follow loan_overdue_reminder_interval_days and
     * loan_overdue_reminder_max (defaults 1 and 0 = every day, no limit). Then one overdue digest a day to approvers.
     * $dryRun: work out the same list but send and change nothing.
     *
     * @return array{0: int, 1: int, 2: list<array{loan: Loan, kind: string}>} [reminders, items in digest, the reminders]
     */
    public function sendReminders(bool $dryRun = false): array
    {
        $today = today();
        $soonDays = max(1, (int) Setting::get('loan_due_soon_days'));
        $interval = max(1, (int) Setting::get('loan_overdue_reminder_interval_days'));
        $maxOverdue = max(0, (int) Setting::get('loan_overdue_reminder_max'));

        $loans = Loan::with('asset', 'user')
            ->where('status', 'approved')
            ->whereNull('returned_on') // reported back, waiting for an approver: do not remind the borrower
            ->where(fn ($q) => $q->whereDate('expected_return', '<=', $today)->orWhereDate('expected_return', $today->copy()->addDays($soonDays)))
            ->where(fn ($q) => $q->whereNull('last_reminder_at')->orWhereDate('last_reminder_at', '<', $today))
            ->whereHas('user', fn ($q) => $q->active()) // leavers and archived can't sign in; the digest still lists their items
            ->get();

        $plan = [];
        foreach ($loans as $loan) {
            $kind = match (true) {
                $loan->expected_return->isSameDay($today) => 'due_today',
                $loan->expected_return->gt($today) => $soonDays === 1 ? 'due_tomorrow' : 'due_soon',
                default => 'overdue',
            };
            if ($kind === 'overdue' && ! $this->overdueReminderDue($loan, $today, $interval, $maxOverdue)) {
                continue;
            }
            $plan[] = ['loan' => $loan, 'kind' => $kind];
            if ($dryRun) {
                continue;
            }
            // Keyed by day: a second run, or a re-run after a crash before the save below, sends nothing new.
            $this->notifyOnce("{$kind}:{$loan->id}:{$today->toDateString()}", $loan->user, new LoanUpdate($kind, new Collection([$loan])));
            $loan->forceFill(['last_reminder_at' => now()]
                + ($kind === 'overdue' ? ['overdue_reminders_sent' => $loan->overdue_reminders_sent + 1] : []))->save();
        }

        $overdue = Loan::with('asset', 'user')->where('status', 'approved')
            ->whereDate('expected_return', '<', $today)->orderBy('expected_return')->get();
        $digest = $overdue->isNotEmpty() && ($dryRun
            ? Setting::get(self::DIGEST_MARKER) !== $today->toDateString()
            : $this->claimDigestDay($today));
        if ($digest && ! $dryRun) {
            $this->safely(fn () => Notification::send($this->approvers(), new LoanUpdate('digest', $overdue)));
        }

        return [count($plan), $digest ? $overdue->count() : 0, $plan];
    }

    /** Active users who can approve (admins included: they hold approve-loans too). */
    public function approvers(): Collection
    {
        return User::permission('approve-loans')->active()->get();
    }

    /**
     * Who gets the "new borrow request" email: the addresses in loan_approval_email_recipients, among active approvers.
     * Empty setting, or nobody on the list still qualifies (left, lost the permission): every approver, as before
     * the setting existed, so a request is never announced to nobody. Who may APPROVE does not change.
     */
    public function approvalRecipients(): Collection
    {
        $approvers = $this->approvers();
        $wanted = self::emailList(Setting::get('loan_approval_email_recipients'));
        if ($wanted === []) {
            return $approvers;
        }
        $chosen = $approvers->filter(fn (User $u) => in_array(Str::lower($u->email), $wanted, true))->values();

        return $chosen->isEmpty() ? $approvers : $chosen;
    }

    /** "a@x.my, B@x.my" -> ['a@x.my', 'b@x.my'] (trimmed, lower case, no blanks or repeats). */
    public static function emailList(mixed $value): array
    {
        // Commas, semicolons, spaces or new lines all separate addresses (a pasted "a@x; b@y" list is two addresses).
        return array_values(array_unique(array_filter(array_map(
            fn ($e) => Str::lower(trim($e)), preg_split('/[\s,;]+/', (string) $value)
        ))));
    }

    /**
     * Stock per category of the request's open items (pending/approved), for the request's dates. There is no quantity:
     * every asset is one row, and an asset is taken on a day when a pending/approved loan overlaps it (Loan::overlapping,
     * which also keeps an overdue unreturned asset taken).
     *   total      active assets in the category
     *   free       not taken by OTHER requests on those dates (this request's own assets count as free here)
     *   requested  this request's items in the category
     *   free_after free - requested (what stays free if this request is approved)
     *   unavailable codes of requested assets that are now inactive or taken by another request (approval would fail)
     *
     * @return list<array{category: string, total: int, free: int, requested: int, free_after: int, unavailable: list<string>}>
     */
    public function stock(LoanRequest $request): array
    {
        return $this->stockTable(null, null, $request)->where('requested', '>', 0)->map(fn (array $r) => [
            'category' => $r['item'], 'total' => $r['total'], 'free' => $r['available'], 'requested' => $r['requested'],
            'free_after' => $r['after'], 'unavailable' => $r['unavailable'],
        ])->values()->all();
    }

    /**
     * Stock of EVERY category (one row per category: assets have no quantity, each is one unit), for [$from, $to]
     * (default today). With $request: its dates, and its own items are left out of on_loan/pending and shown as
     * requested / after instead. Fixed number of queries whatever the row count. Lowest "after" first.
     *   total      active assets
     *   on_loan    taken by an approved loan on those dates (overdue unreturned items stay taken)
     *   pending    taken only by a pending (open) request on those dates
     *   available  total - on_loan - pending
     *   requested  items of $request in the category; after = available - requested
     *   low        after <= setting loan_low_stock_at
     *   unavailable codes of $request's items that are inactive or taken by another request (approval would fail)
     *
     * @return BaseCollection<int, array{category_id: int, item: string, price: ?string, total: int, on_loan: int, pending: int, available: int, requested: int, after: int, low: bool, unavailable: list<string>}>
     */
    public function stockTable($from = null, $to = null, ?LoanRequest $request = null): BaseCollection
    {
        $mine = $request ? $request->loans()->whereIn('status', Loan::ACTIVE)->with('asset')->get() : new Collection;
        if ($request && $mine->isEmpty()) {
            return collect();
        }
        $from = $mine->first()?->date_out ?? Carbon::parse($from ?? today())->startOfDay();
        $to = $mine->first()?->expected_return ?? Carbon::parse($to ?? $from)->startOfDay();

        $assets = Asset::active()->get(['id', 'category_id', 'price']);
        // asset_id => 'approved' | 'pending' (approved wins). Filtered in PHP: no long IN (...) list for old SQLite.
        $taken = Loan::overlapping($from, $to)->when($request, fn ($q) => $q->where('loan_request_id', '!=', $request->id))
            ->get(['asset_id', 'status'])->groupBy('asset_id')
            ->map(fn ($loans) => $loans->contains('status', 'approved') ? 'approved' : 'pending');
        $names = Category::pluck('name', 'id');
        $byCategory = $assets->groupBy('category_id');
        $low = (int) Setting::get('loan_low_stock_at');

        return $byCategory->keys()->merge($mine->pluck('asset.category_id'))->unique()->map(function ($id) use ($byCategory, $taken, $names, $mine, $low) {
            $states = collect($byCategory[$id] ?? [])->map(fn (Asset $a) => $taken[$a->id] ?? null);
            $prices = collect($byCategory[$id] ?? [])->pluck('price')->filter(fn ($p) => $p !== null)->map(fn ($p) => (float) $p);
            $total = $states->count();
            $onLoan = $states->filter(fn ($s) => $s === 'approved')->count();
            $pending = $states->filter(fn ($s) => $s === 'pending')->count();
            $requested = $mine->filter(fn (Loan $l) => $l->asset->category_id == $id);

            return [
                'category_id' => (int) $id,
                'item' => $names[$id] ?? 'Unknown',
                // "RM 50.00", or "RM 50.00 – RM 80.00" when units differ; null when no unit has a price.
                'price' => $prices->isEmpty() ? null : collect([$prices->min(), $prices->max()])->unique()->map(fn ($p) => Asset::money($p))->join(' – '),
                'total' => $total,
                'on_loan' => $onLoan,
                'pending' => $pending,
                'available' => $available = $total - $onLoan - $pending,
                'requested' => $requested->count(),
                'after' => $after = $available - $requested->count(),
                'low' => $after <= $low,
                'unavailable' => $requested->filter(fn (Loan $l) => ! $l->asset->is_active || isset($taken[$l->asset_id]))
                    ->map(fn (Loan $l) => $l->asset->code)->values()->all(),
            ];
        })->sortBy([['after', 'asc'], ['item', 'asc']])->values();
    }

    /** True when the stock block needs a warning: something would go below zero or is no longer available. */
    public static function stockHasProblem(array $stock): bool
    {
        return collect($stock)->contains(fn (array $s) => $s['free_after'] < 0 || $s['unavailable'] !== []);
    }

    /** First overdue reminder at once; later ones every $interval days, at most $max in total (0 = no limit). */
    private function overdueReminderDue(Loan $loan, Carbon $today, int $interval, int $max): bool
    {
        if ($max > 0 && (int) $loan->overdue_reminders_sent >= $max) {
            return false;
        }

        return (int) $loan->overdue_reminders_sent === 0 || $loan->last_reminder_at === null
            || $loan->last_reminder_at->copy()->startOfDay()->lte($today->copy()->subDays($interval));
    }

    /** Stored once-a-day guard for the digest: true only for the first caller of the day. */
    private function claimDigestDay(Carbon $today): bool
    {
        return DB::transaction(function () use ($today) {
            if (Setting::get(self::DIGEST_MARKER) === $today->toDateString()) {
                return false;
            }
            Setting::put(self::DIGEST_MARKER, $today->toDateString());

            return true;
        });
    }

    /** Notifications are queued after the data is saved; a queue or mail problem must never fail the loan action. */
    private function safely(Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Queues $notification to $to at most once per $key (e.g. "approved:12"), so a retried action or a re-run reminder
     * never mails twice. The marker is kept 30 days (cache add = INSERT OR IGNORE, fine on old SQLite) and removed if
     * queueing fails, so a later try can still send. A failure is logged, never thrown at the user.
     */
    private function notifyOnce(string $key, object $to, LoanUpdate $notification): void
    {
        $key = 'loan-mail:'.$key;
        try {
            if (Cache::add($key, 1, now()->addDays(30))) {
                $to->notify($notification);
            }
        } catch (\Throwable $e) {
            $this->safely(fn () => Cache::forget($key));
            report($e);
        }
    }

    /** Throws if any asset has a pending/approved, unreturned loan overlapping [$from, $to]; says which dates are taken. */
    private function assertNoClash(Collection $assets, $from, $to, ?int $ignoreRequestId = null): void
    {
        $taken = Loan::whereIn('asset_id', $assets->pluck('id'))->overlapping($from, $to)
            ->when($ignoreRequestId, fn ($q) => $q->where('loan_request_id', '!=', $ignoreRequestId))
            ->orderBy('date_out')->get()->groupBy('asset_id');

        $errors = $assets->filter(fn (Asset $a) => $taken->has($a->id))
            ->map(fn (Asset $a) => "{$a->code} {$a->name} is already booked: ".$taken[$a->id]->map->period()->join(', ').'.')
            ->values()->all();

        if ($errors) {
            throw ValidationException::withMessages(['asset_ids' => $errors]);
        }
    }

    /** On every day of [$from, $to], the user's active loans plus $adding must not exceed the limit. */
    private function assertWithinLimit(User $user, int $adding, Carbon $from, Carbon $to): void
    {
        $max = (int) config('loans.max_items_per_user');
        $loans = Loan::where('user_id', $user->id)->overlapping($from, $to)->get();

        // The busiest day is always a day some loan starts (clipped to $from), so only those days need checking.
        $days = $loans->map(fn (Loan $l) => $l->date_out->max($from))->push($from);
        foreach ($days as $day) {
            $held = $loans->filter(fn (Loan $l) => $l->date_out->lte($day) && ($l->isOverdue() || $l->expected_return->gte($day)))->count();
            if ($held + $adding > $max) {
                $this->fail('asset_ids', "You can only borrow {$max} items at the same time.");
            }
        }
    }

    /** Still pending, and not decided by the borrower (logged in, or from an email link sent to their address). */
    private function lockPending(LoanRequest $request, ?User $approver = null, ?string $viaEmail = null): LoanRequest
    {
        $request = LoanRequest::with('user')->whereKey($request->id)->lockForUpdate()->firstOrFail();
        if ($request->status !== 'pending') {
            $this->fail('request', "This request was already {$request->status}.");
        }
        $own = ($approver && (int) $approver->id === (int) $request->user_id)
            || ($viaEmail && Str::lower($viaEmail) === Str::lower((string) $request->user?->email));
        if ($own) {
            $this->fail('request', 'You cannot approve or reject your own borrow request. Another approver must decide.');
        }

        return $request;
    }

    private function decided(LoanRequest $request, string $status, ?string $viaEmail = null): LoanRequest
    {
        $request->load('loans.asset', 'user');
        ActivityLogger::audit("loan.{$status}", $request, ['status' => 'pending'],
            ['status' => $status] + ($request->rejection_reason ? ['rejection_reason' => $request->rejection_reason] : [])
            + ($viaEmail ? ['via_email_link' => $viaEmail] : []));
        $this->notifyOnce("{$status}:{$request->id}", $request->user, new LoanUpdate($status, $request->loans->where('status', $status)->values()));

        return $request;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
