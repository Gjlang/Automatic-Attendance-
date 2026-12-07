<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A pending / rejected attempt HR may be notified about. Delivery state only, see AttendanceAlertService. */
class AttendanceAlert extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['work_date' => 'date', 'notified_at' => 'datetime'];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(AttendanceAttempt::class, 'attempt_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
