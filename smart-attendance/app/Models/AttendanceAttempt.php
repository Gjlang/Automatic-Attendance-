<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceAttempt extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'device_time' => 'datetime',
            'server_time' => 'datetime',
            'flags' => 'array',
            'gps_flags' => 'array',
            'distance_m' => 'float',
            'accuracy_m' => 'float',
            'location_borderline' => 'boolean',
            'face_score' => 'float',
            'liveness_score' => 'float',
            'match_margin' => 'float',
        ];
    }

    public function gpsReadings(): HasMany
    {
        return $this->hasMany(GpsReading::class, 'attempt_id');
    }

    public function faceVerifications(): HasMany
    {
        return $this->hasMany(FaceVerification::class, 'attempt_id');
    }

    public function livenessChecks(): HasMany
    {
        return $this->hasMany(LivenessCheck::class, 'attempt_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** R27: the kiosk device this scan came from (null = the employee's own phone). */
    public function kiosk(): BelongsTo
    {
        return $this->belongsTo(Kiosk::class);
    }
}
