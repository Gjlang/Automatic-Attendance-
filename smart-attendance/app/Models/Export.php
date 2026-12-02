<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A requested export file. Downloads are permission-checked and expire (attendance.exports.ttl_hours). */
class Export extends Model
{
    protected $guarded = [];

    protected $hidden = ['file_path'];

    protected function casts(): array
    {
        return ['log_types' => 'array', 'filters' => 'array', 'expires_at' => 'datetime'];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isDownloadable(): bool
    {
        return $this->status === 'ready' && $this->expires_at?->isFuture();
    }
}
