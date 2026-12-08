<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\LoanUpdate;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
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
        $stock = $this->stock($request); // snapshot: the email shows stock at the time of the request
        $this->safely(fn () => Notification::send($this->approvalRecipients(), new LoanUpdate('submitted', $request->loans, $stock)));
        $this->safely(fn () => $user->notify(new LoanUpdate('received', $request->loans)));

        return $request;
    }

    public function approve(LoanRequest $request, User $approver): LoanRequest
    {
        $request = DB::transaction(function () use ($request, $approver) {
            $request = $this->lockPending($request);
            $loans = $request->loans()->where('status', 'pending')->get();
            if ($loans->isEmpty()) {
                $this->fail('request', 'This request has no items left to approve.');
            }
            $assets = Asset::whereIn('id', $loans->pluck('asset_id'))->orderBy('id')->lockForUpdate()->get();
            // Re-check: another request may have been approved for the same dates since this one was made.
            $this->assertNoClash($assets, $loans->first()->date_out, $loans->first()->expected_return, $request->id);

            $request->loans()->where('status', 'pending')->update(['status' => 'approved']);
            $request->update(['status' => 'approved', 'decided_by' => $approver->id, 'decided_at' => now()]);

            return $request;
        });

        return $this->decided($request, 'approved');
    }

    /** $reason is optional (max 500 characters, checked by the controller); empty = no reason, as before. */
    public function reject(LoanRequest $request, User $approver, ?string $reason = null): LoanRequest
    {
        $reason = trim((string) $reason) ?: null;
        $request = DB::transaction(function () use ($request, $approver, $reason) {
            $request = $this->lockPending($request);
            $request->loans()->where('status', 'pending')->update(['status' => 'rejected']);
            $request->update(['status' => 'rejected', 'decided_by' => $approver->id, 'decided_at' => now(), 'rejection_reason' => $reason]);

            return $request;
        });

        return $this->decided($request, 'rejected');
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

    /** No approval needed. $returnedOn defaults to today and must be between Date Out and today. */
    public function return(Loan $loan, ?string $returnedOn = null): Loan
    {
        $loan = DB::transaction(function () use ($loan, $returnedOn) {
            $loan = Loan::whereKey($loan->id)->lockForUpdate()->firstOrFail();
            if (! $loan->canReturn()) {
                $this->fail('loan', 'Only a borrowed item can be returned. Cancel a booking that has not started instead.');
            }
            $on = $returnedOn ? Carbon::parse($returnedOn)->startOfDay() : today();
            if ($on->lt($loan->date_out) || $on->gt(today())) {
                $this->fail('returned_on', 'The return date must be between Date Out and today.');
            }
            $loan->update(['status' => 'returned', 'returned_on' => $on]);

            return $loan;
        });

        $loan->load('asset', 'user');
        ActivityLogger::audit('loan.returned', $loan, null, ['returned_on' => $loan->returned_on->toDateString(), 'late' => $loan->isLate()]);
        $this->safely(fn () => $loan->user->notify(new LoanUpdate('returned', new Collection([$loan]))));

        return $loan;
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
            ->where(fn ($q) => $q->whereDate('expected_return', '<=', $today)->orWhereDate('expected_return', $today->copy()->addDays($soonDays)))
            ->where(fn ($q) => $q->whereNull('last_reminder_at')->orWhereDate('last_reminder_at', '<', $today))
            ->whereRelation('user', 'status', 'active') // leavers can't sign in; the digest still lists their items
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
            $this->safely(fn () => $loan->user->notify(new LoanUpdate($kind, new Collection([$loan]))));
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
        return User::permission('approve-loans')->where('status', 'active')->get();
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
        return array_values(array_unique(array_filter(array_map(
            fn ($e) => Str::lower(trim($e)), explode(',', (string) $value)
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
        $items = $request->loans()->whereIn('status', Loan::ACTIVE)->with('asset.category')->get();
        if ($items->isEmpty()) {
            return [];
        }
        $taken = Loan::overlapping($items->first()->date_out, $items->first()->expected_return)
            ->where('loan_request_id', '!=', $request->id)->pluck('asset_id')->unique();

        return $items->groupBy(fn (Loan $l) => $l->asset->category_id)->map(function ($loans) use ($taken) {
            $category = $loans->first()->asset->category;
            $active = Asset::active()->where('category_id', $category->id)->pluck('id');
            $free = $active->diff($taken)->count();

            return [
                'category' => $category->name,
                'total' => $active->count(),
                'free' => $free,
                'requested' => $loans->count(),
                'free_after' => $free - $loans->count(),
                'unavailable' => $loans->filter(fn (Loan $l) => ! $l->asset->is_active || $taken->contains($l->asset_id))
                    ->map(fn (Loan $l) => $l->asset->code)->values()->all(),
            ];
        })->values()->all();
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

    private function lockPending(LoanRequest $request): LoanRequest
    {
        $request = LoanRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
        if ($request->status !== 'pending') {
            $this->fail('request', "This request was already {$request->status}.");
        }

        return $request;
    }

    private function decided(LoanRequest $request, string $status): LoanRequest
    {
        $request->load('loans.asset', 'user');
        ActivityLogger::audit("loan.{$status}", $request, ['status' => 'pending'],
            ['status' => $status] + ($request->rejection_reason ? ['rejection_reason' => $request->rejection_reason] : []));
        $this->safely(fn () => $request->user->notify(new LoanUpdate($status, $request->loans->where('status', $status)->values())));

        return $request;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
