<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $guarded = [];

    /** Read a setting. Falls back to config('attendance.defaults.<key>'). */
    public static function get(string $key, mixed $default = null): mixed
    {
        $row = static::where('key', $key)->first();

        if ($row && $row->value !== null) {
            return json_decode($row->value, true);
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
