<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Append-only. A liveness test lab measurement (no image is stored). */
class LivenessLabTest extends Model
{
    public const SAMPLE_TYPES = ['live_face', 'printed_photo', 'screen_photo', 'video_replay', 'other'];

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['score' => 'float', 'passed' => 'boolean', 'signals' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Lab results are append-only.'));
        static::deleting(fn () => throw new LogicException('Lab results are append-only.'));
    }
}
