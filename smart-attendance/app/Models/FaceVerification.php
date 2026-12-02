<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only. One face check of an attendance attempt. */
class FaceVerification extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $hidden = ['selfie_path', 'frame_paths'];

    protected function casts(): array
    {
        return ['match_score' => 'float', 'quality' => 'float', 'frame_paths' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Face verifications are append-only.'));
        static::deleting(fn () => throw new LogicException('Face verifications are append-only.'));
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(AttendanceAttempt::class, 'attempt_id');
    }
}
