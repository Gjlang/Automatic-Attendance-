<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An employee's data-protection request (access, correction, deletion, objection, concern). */
class PrivacyRequest extends Model
{
    public const TYPES = ['access', 'correction', 'deletion', 'objection', 'concern'];

    public const STATUSES = ['open', 'in_progress', 'completed', 'rejected'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['due_date' => 'date', 'closed_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, ['open', 'in_progress'], true) && $this->due_date->isPast();
    }
}
