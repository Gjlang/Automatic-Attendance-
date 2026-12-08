<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    /** Container key of the per-request settings map (bound as scoped in AppServiceProvider). */
    public const CACHE = 'settings.all';

    protected $guarded = [];

    protected static function booted(): void
    {
        // Any write (put(), create, update, delete) is visible to the next get() in the same request.
        static::saved(fn () => app()->forgetInstance(self::CACHE));
        static::deleted(fn () => app()->forgetInstance(self::CACHE));
    }

    /** Read a setting. Falls back to config('attendance.defaults.<key>'). */
    public static function get(string $key, mixed $default = null): mixed
    {
        $value = app(self::CACHE)[$key] ?? null;

        if ($value !== null) {
            return json_decode($value, true);
        }

        return config("attendance.defaults.{$key}", $default);
    }

    public static function put(string $key, mixed $value, ?int $userId = null): void
    {
        static::updateOrCreate(
            ['key' => $key],
            ['value' => json_encode($value), 'updated_by' => $userId]
        );
    }
}
