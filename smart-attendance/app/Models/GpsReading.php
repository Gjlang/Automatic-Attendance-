<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only. One raw browser GPS reading of an attendance attempt. */
class GpsReading extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'accuracy_m' => 'float',
            'distance_m' => 'float',
            'flags' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('GPS readings are append-only.'));
        static::deleting(fn () => throw new LogicException('GPS readings are append-only.'));
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(AttendanceAttempt::class, 'attempt_id');
    }
}
