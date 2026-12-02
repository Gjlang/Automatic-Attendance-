<?php

namespace App\Services;

use App\Models\AccessLog;
use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

/** Single place every module uses to write audit and access logs. */
class ActivityLogger
{
    public static function audit(
        string $action,
        ?Model $subject = null,
        ?array $old = null,
        ?array $new = null,
        ?string $reason = null,
    ): AuditLog {
        return AuditLog::create([
            'actor_id' => auth()->id(),
            'action' => $action,
            'subject_type' => $subject ? $subject::class : null,
            'subject_id' => $subject?->getKey(),
            'old_values' => $old,
            'new_values' => $new,
            'reason' => $reason,
            'ip' => request()->ip(),
            'user_agent' => substr((string) request()->userAgent(), 0, 255),
            'created_at' => now(),
        ]);
    }

    public static function access(string $resourceType, ?int $resourceId, string $action): AccessLog
    {
        return AccessLog::create([
            'actor_id' => auth()->id(),
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'action' => $action,
            'ip' => request()->ip(),
            'created_at' => now(),
        ]);
    }
}
