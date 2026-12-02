<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One workday of one employee: links the morning check-in and the evening check-out. */
class AttendanceDay extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'expected_end_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function records(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(AttendanceBreak::class);
    }

    public function checkIn(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'check_in_record_id');
    }

    public function checkOut(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'check_out_record_id');
    }
}
