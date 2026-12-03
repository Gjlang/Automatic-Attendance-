<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;
use App\Notifications\LoanUpdate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/** Every asset-loan business rule lives here: borrowing, clashes, the per-user limit, approval, returns, reminders. */
class LoanService
{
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
        Notification::send($this->approvers(), new LoanUpdate('submitted', $request->loans));
        $user->notify(new LoanUpdate('received', $request->loans));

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

    public function reject(LoanRequest $request, User $approver): LoanRequest
    {
        $request = DB::transaction(function () use ($request, $approver) {
            $request = $this->lockPending($request);
            $request->loans()->where('status', 'pending')->update(['status' => 'rejected']);
            $request->update(['status' => 'rejected', 'decided_by' => $approver->id, 'decided_at' => now()]);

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
        $loan->user->notify(new LoanUpdate('returned', new Collection([$loan])));

        return $loan;
    }

    /**
     * Daily (loans:remind): due tomorrow, due today and overdue reminders, at most one per loan per day
     * (last_reminder_at), then one overdue digest to approvers. Returns [reminders sent, items in digest].
     */
    public function sendReminders(): array
    {
        $today = today();
        $loans = Loan::with('asset', 'user')
            ->where('status', 'approved')
            ->whereDate('expected_return', '<=', $today->copy()->addDay())
            ->where(fn ($q) => $q->whereNull('last_reminder_at')->orWhereDate('last_reminder_at', '<', $today))
            ->whereRelation('user', 'status', 'active') // leavers can't sign in; the digest still lists their items
            ->get();

        foreach ($loans as $loan) {
            $kind = match (true) {
                $loan->expected_return->isSameDay($today->copy()->addDay()) => 'due_tomorrow',
                $loan->expected_return->isSameDay($today) => 'due_today',
                default => 'overdue',
            };
            $loan->user->notify(new LoanUpdate($kind, new Collection([$loan])));
            $loan->forceFill(['last_reminder_at' => now()])->save();
        }

        $overdue = Loan::with('asset', 'user')->where('status', 'approved')
            ->whereDate('expected_return', '<', $today)->orderBy('expected_return')->get();
        // shortcut: once-a-day guard lives in the cache, so clearing the cache allows a second digest that day.
        $digest = $overdue->isNotEmpty() && Cache::add('loans:digest:'.$today->toDateString(), true, now()->addDays(2));
        if ($digest) {
            Notification::send($this->approvers(), new LoanUpdate('digest', $overdue));
        }

        return [$loans->count(), $digest ? $overdue->count() : 0];
    }

    /** Active users who can approve (admins included: they hold approve-loans too). */
    public function approvers(): Collection
    {
        return User::permission('approve-loans')->where('status', 'active')->get();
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
        ActivityLogger::audit("loan.{$status}", $request, ['status' => 'pending'], ['status' => $status]);
        $request->user->notify(new LoanUpdate($status, $request->loans->where('status', $status)->values()));

        return $request;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
