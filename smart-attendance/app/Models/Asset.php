<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Asset extends Model
{
    protected $fillable = ['code', 'category_id', 'name', 'location', 'asset_number', 'notes', 'is_active', 'price'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'price' => 'decimal:2']; // asset_number stays a plain string on purpose
    }

    /** "RM 1,234.50", or null when no price is set. */
    public static function money(float|string|null $amount): ?string
    {
        return $amount === null ? null : 'RM '.number_format((float) $amount, 2);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }

    /** Approved = handed out or booked, not yet returned. Eager load this for status(). */
    public function approvedLoans(): HasMany
    {
        return $this->hasMany(Loan::class)->where('status', 'approved');
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** Calculated, never stored: overdue | borrowed | reserved | available. */
    public function status(): string
    {
        $loans = $this->approvedLoans;

        return match (true) {
            $loans->contains(fn (Loan $l) => $l->isOverdue()) => 'overdue',
            $loans->contains(fn (Loan $l) => $l->hasStarted()) => 'borrowed',
            $loans->isNotEmpty() => 'reserved',
            default => 'available',
        };
    }
}
