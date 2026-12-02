<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only. Logins, failed logins, logouts, password resets, lockouts, role changes, device revocations. */
class SecurityLog extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Security logs are append-only.'));
        static::deleting(fn () => throw new LogicException('Security logs are append-only.'));
    }

    /** Never pass passwords or tokens in $details. */
    public static function record(string $event, ?User $user = null, ?string $email = null, array $details = []): self
    {
        return static::create([
            'user_id' => $user?->id,
            'email' => $email ?? $user?->email,
            'event' => $event,
            'ip' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 255),
            'details' => $details ?: null,
            'created_at' => now(),
        ]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
