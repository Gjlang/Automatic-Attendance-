<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * R27: a shared check-in device at the office (Admin > Kiosks). No user account: the device holds a long random
 * cookie (only its SHA-256 is stored here). The cookie is sent to /kiosk pages only. Revoked = stops at once.
 */
class Kiosk extends Model
{
    public const COOKIE = 'kiosk_token';

    public const COOKIE_MINUTES = 60 * 24 * 365;

    protected $fillable = ['name', 'token_hash', 'allowed_ips', 'active', 'paired_by', 'revoked_at', 'last_seen_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'revoked_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    /** The working kiosk of a cookie value, or null (unknown, revoked or switched off). */
    public static function fromToken(?string $token): ?self
    {
        return $token ? self::where('token_hash', hash('sha256', $token))->where('active', true)->whereNull('revoked_at')->first() : null;
    }

    /** @return list<string> */
    public static function parseIps(?string $value): array
    {
        return array_values(array_unique(array_filter(preg_split('/[\s,;]+/', trim((string) $value)))));
    }

    /** Empty list = any IP. Exact addresses only (the office's public IP as the server sees it). */
    public function allowsIp(?string $ip): bool
    {
        $ips = self::parseIps($this->allowed_ips);

        return $ips === [] || in_array((string) $ip, $ips, true);
    }

    public function pairedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paired_by');
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(AttendanceAttempt::class);
    }
}
