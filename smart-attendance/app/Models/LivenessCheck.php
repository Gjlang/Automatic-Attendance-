<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only. One liveness (anti-spoofing) check of an attendance attempt. */
class LivenessCheck extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['score' => 'float', 'signals' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Liveness checks are append-only.'));
        static::deleting(fn () => throw new LogicException('Liveness checks are append-only.'));
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(AttendanceAttempt::class, 'attempt_id');
    }
}
