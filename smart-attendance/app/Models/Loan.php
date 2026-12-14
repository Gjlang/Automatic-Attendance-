<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Loan extends Model
{
    /** Statuses that hold an asset (and count toward the per-user limit). */
    public const ACTIVE = ['pending', 'approved'];

    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled', 'returned'];

    protected $fillable = ['loan_request_id', 'asset_id', 'user_id', 'date_out', 'expected_return', 'returned_on', 'status', 'last_reminder_at', 'overdue_reminders_sent'];

    protected function casts(): array
    {
        return [
            'date_out' => 'date',
            'expected_return' => 'date',
            'returned_on' => 'date',
            'last_reminder_at' => 'datetime',
        ];
    }

    public function loanRequest(): BelongsTo
    {
        return $this->belongsTo(LoanRequest::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Active loans that occupy any day of [$from, $to]. An overdue loan still holds its asset until it is
     * returned, so it overlaps every range from today on. whereDate: the date cast stores a time on SQLite.
     */
    public function scopeOverlapping(Builder $query, $from, $to): void
    {
        $query->whereIn('status', self::ACTIVE)
            ->whereDate('date_out', '<=', $to)
            ->where(fn ($q) => $q->whereDate('expected_return', '>=', $from)
                ->orWhere(fn ($q) => $q->where('status', 'approved')->whereDate('expected_return', '<', today())));
    }

    public function hasStarted(): bool
    {
        return $this->date_out->lte(today());
    }

    public function isOverdue(): bool
    {
        return $this->status === 'approved' && $this->expected_return->lt(today());
    }

    public function isLate(): bool
    {
        return $this->returned_on !== null && $this->returned_on->gt($this->expected_return);
    }

    public function daysLate(): int
    {
        return max(0, (int) $this->expected_return->diffInDays($this->returned_on ?? today(), false));
    }

    public function canCancel(): bool
    {
        return $this->status === 'pending' || ($this->status === 'approved' && ! $this->hasStarted());
    }

    /** Borrowed (approved and started). The borrower may report the return once; an approver may confirm it. */
    public function canReturn(): bool
    {
        return $this->status === 'approved' && $this->hasStarted();
    }

    /**
     * The borrower says it is back (returned_on filled in) but no approver has confirmed it yet. The item still counts
     * as on loan for stock until Chang, Lyndon or Annie (approvers) confirm. No new column: returned_on while approved.
     */
    public function returnRequested(): bool
    {
        return $this->status === 'approved' && $this->returned_on !== null;
    }

    /** overdue | borrowed | booked | late | <status>, for badges. */
    public function displayStatus(): string
    {
        return match (true) {
            $this->returnRequested() => 'return_requested',
            $this->isOverdue() => 'overdue',
            $this->status === 'approved' => $this->hasStarted() ? 'borrowed' : 'reserved',
            $this->status === 'returned' && $this->isLate() => 'late',
            default => $this->status,
        };
    }

    public function period(): string
    {
        return $this->date_out->format('d M Y').' to '.$this->expected_return->format('d M Y')
            .($this->isOverdue() ? ' (overdue, not returned yet)' : '');
    }
}
