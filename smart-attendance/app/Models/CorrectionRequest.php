<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CorrectionRequest extends Model
{
    protected $guarded = [];

    protected $hidden = ['attachment_path'];

    protected function casts(): array
    {
        return ['work_date' => 'date', 'requested_change' => 'array', 'decided_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** The scan record the request is about (for an appeal: the pending / rejected scan). */
    public function record(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'attendance_record_id');
    }

    /** An appeal asks HR to accept a pending / rejected scan as it was (no new times). */
    public function isAppeal(): bool
    {
        return ($this->requested_change['type'] ?? null) === 'appeal';
    }
}
