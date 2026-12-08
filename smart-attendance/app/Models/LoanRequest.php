<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One borrow request: up to config('loans.max_items_per_user') assets with the same dates, one loans row each. */
class LoanRequest extends Model
{
    protected $fillable = ['user_id', 'status', 'decided_by', 'decided_at', 'rejection_reason'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function loans(): HasMany
    {
        return $this->hasMany(Loan::class);
    }
}
