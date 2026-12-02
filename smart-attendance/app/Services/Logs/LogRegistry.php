<?php

namespace App\Services\Logs;

use App\Models\AccessLog;
use App\Models\AttendanceAttempt;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\CorrectionRequest;
use App\Models\ExportLog;
use App\Models\GpsReading;
use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The eight log types of the Logs section. One definition drives the screen table, filters, export columns,
 * masking and the permission check, so screen and export always agree.
 *
 * Exports never contain face embeddings or photo files (only photo reference IDs). Passwords, tokens, nonces
 * and secrets are masked wherever they could appear (see mask()).
 */
class LogRegistry
{
    /** Audit, access, security and export logs need export-sensitive-logs (Super Admin) on top of export-logs. */
    public const SENSITIVE = ['audit', 'access', 'security', 'export'];

    public static function keys(): array
    {
        return array_keys(self::definitions());
    }

    public static function get(string $type): array
    {
        return self::definitions()[$type] ?? abort(404);
    }

    public static function canAccess(User $user, string $type): bool
    {
        return $user->can('export-logs') && (! in_array($type, self::SENSITIVE, true) || $user->can('export-sensitive-logs'));
    }

    /** @return list<string> */
    public static function accessibleTypes(User $user): array
    {
        return array_values(array_filter(self::keys(), fn ($t) => self::canAccess($user, $t)));
    }

    /** Filtered query (from, to, user_id, department_id, status, q). */
    public static function query(string $type, array $f): Builder
    {
        $def = self::get($type);
        /** @var Builder $q */
        $q = ($def['query'])();
        $date = $def['date'];

        return $q
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where($date, '>=', $d.' 00:00:00'))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where($date, '<=', $d.' 23:59:59'))
            ->when($f['user_id'] ?? null, fn ($q, $id) => ($def['user'])($q, fn ($u) => $u->whereKey($id)))
            ->when($f['department_id'] ?? null, fn ($q, $d) => ($def['user'])($q, fn ($u) => $u->where('department_id', $d)))
            ->when(($f['status'] ?? null) && $def['status'], fn ($q) => $q->where($def['status'], $f['status']))
            ->when($f['q'] ?? null, fn ($q, $term) => ($def['search'])($q, $term))
            ->orderByDesc($q->getModel()->getTable().'.id');
    }

    public static function row(string $type, $model): array
    {
        return array_map(fn ($v) => is_array($v) ? json_encode(self::mask($v), JSON_UNESCAPED_SLASHES) : $v, (self::get($type)['map'])($model));
    }

    /** Recursively masks values whose key looks like a secret. */
    public static function mask(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/pass|token|nonce|secret|embedding|remember/i', $key)) {
                $data[$key] = '[masked]';
            } elseif (is_array($value)) {
                $data[$key] = self::mask($value);
            }
        }

        return $data;
    }

    private static function maskNonce(?string $nonce): string
    {
        return $nonce ? substr($nonce, 0, 4).'…' : '';
    }

    private static function definitions(): array
    {
        $viaUser = fn (Builder $q, callable $c) => $q->whereHas('user', $c);
        $byUserName = fn (Builder $q, string $t) => $q->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$t}%")->orWhere('employee_id', 'like', "%{$t}%"));

        return [
            'attendance' => [
                'label' => 'Attendance log',
                'query' => fn () => AttendanceRecord::query()->with(['user', 'attempt', 'reviewer']),
                'date' => 'attendance_records.server_time', 'status' => 'status',
                'user' => $viaUser, 'search' => $byUserName,
                'columns' => ['ID', 'Employee', 'Employee ID', 'Type', 'Server time', 'Device time', 'Status', 'Original status',
                    'Source', 'Attempt ID', 'Correction request ID', 'Needs review', 'Reviewed by', 'Decision', 'Superseded at', 'Last modified'],
                'map' => fn (AttendanceRecord $r) => [$r->id, $r->user?->name, $r->user?->employee_id, $r->type, (string) $r->server_time,
                    (string) $r->attempt?->device_time, $r->status, $r->original_status, $r->source, $r->attempt_id, $r->correction_request_id,
                    $r->needs_review ? 'yes' : 'no', $r->reviewer?->name, $r->review_decision, (string) $r->superseded_at, (string) $r->updated_at],
            ],
            'verification' => [
                'label' => 'Verification attempt log',
                'query' => fn () => AttendanceAttempt::query()->with(['user', 'faceVerifications:id,attempt_id']),
                'date' => 'attendance_attempts.server_time', 'status' => 'final_result',
                'user' => $viaUser, 'search' => $byUserName,
                'columns' => ['ID', 'Employee', 'Type', 'Server time', 'Device time', 'GPS result', 'Distance m', 'Accuracy m', 'Borderline',
                    'GPS flags', 'Face result', 'Face score', 'Liveness result', 'Liveness score', 'Final result', 'IP', 'User agent',
                    'Nonce (masked)', 'Photo reference IDs'],
                'map' => fn (AttendanceAttempt $a) => [$a->id, $a->user?->name, $a->type, (string) $a->server_time, (string) $a->device_time,
                    $a->location_result, $a->distance_m, $a->accuracy_m, $a->location_borderline ? 'yes' : 'no', implode(', ', $a->gps_flags ?? []),
                    $a->face_result, $a->face_score, $a->liveness_result, $a->liveness_score, $a->final_result, $a->ip, $a->user_agent,
                    self::maskNonce($a->nonce), $a->faceVerifications->pluck('id')->implode(', ')],
            ],
            'gps' => [
                'label' => 'GPS log',
                'query' => fn () => GpsReading::query()->with('attempt.user'),
                'date' => 'gps_readings.created_at', 'status' => null,
                'user' => fn (Builder $q, callable $c) => $q->whereHas('attempt.user', $c),
                'search' => fn (Builder $q, string $t) => $q->whereHas('attempt.user', fn ($u) => $u->where('name', 'like', "%{$t}%")),
                'columns' => ['ID', 'Attempt ID', 'Employee', 'Latitude', 'Longitude', 'Accuracy m', 'Distance from office m', 'Flags', 'Time'],
                'map' => fn (GpsReading $g) => [$g->id, $g->attempt_id, $g->attempt?->user?->name, $g->latitude, $g->longitude,
                    $g->accuracy_m, $g->distance_m, implode(', ', $g->flags ?? []), (string) $g->created_at],
            ],
            'audit' => [
                'label' => 'Audit log',
                'query' => fn () => AuditLog::query()->with('actor'),
                'date' => 'audit_logs.created_at', 'status' => null,
                'user' => fn (Builder $q, callable $c) => $q->whereHas('actor', $c),
                'search' => fn (Builder $q, string $t) => $q->where('action', 'like', "%{$t}%"),
                'columns' => ['ID', 'Time', 'Actor', 'Action', 'Subject', 'Subject ID', 'Old values', 'New values', 'Reason', 'IP'],
                'map' => fn (AuditLog $l) => [$l->id, (string) $l->created_at, $l->actor?->name ?? 'System', $l->action,
                    $l->subject_type ? class_basename($l->subject_type) : null, $l->subject_id, $l->old_values ?? [], $l->new_values ?? [], $l->reason, $l->ip],
            ],
            'access' => [
                'label' => 'Access log',
                'query' => fn () => AccessLog::query()->with('actor'),
                'date' => 'access_logs.created_at', 'status' => null,
                'user' => fn (Builder $q, callable $c) => $q->whereHas('actor', $c),
                'search' => fn (Builder $q, string $t) => $q->where('resource_type', 'like', "%{$t}%"),
                'columns' => ['ID', 'Time', 'Actor', 'Resource', 'Resource ID', 'Action', 'IP'],
                'map' => fn (AccessLog $l) => [$l->id, (string) $l->created_at, $l->actor?->name, $l->resource_type, $l->resource_id, $l->action, $l->ip],
            ],
            'security' => [
                'label' => 'Login and security log',
                'query' => fn () => SecurityLog::query()->with('user'),
                'date' => 'security_logs.created_at', 'status' => 'event',
                'user' => $viaUser,
                'search' => fn (Builder $q, string $t) => $q->where(fn ($w) => $w->where('email', 'like', "%{$t}%")->orWhere('event', 'like', "%{$t}%")),
                'columns' => ['ID', 'Time', 'User', 'Email', 'Event', 'IP', 'User agent', 'Details'],
                'map' => fn (SecurityLog $l) => [$l->id, (string) $l->created_at, $l->user?->name, $l->email, $l->event, $l->ip, $l->user_agent, $l->details ?? []],
            ],
            'export' => [
                'label' => 'Export log',
                'query' => fn () => ExportLog::query()->with('user'),
                'date' => 'export_logs.created_at', 'status' => 'format',
                'user' => $viaUser,
                'search' => fn (Builder $q, string $t) => $q->where('log_types', 'like', "%{$t}%"),
                'columns' => ['ID', 'Time', 'User', 'Kind', 'Logs / report', 'Filters', 'Format', 'Rows', 'Export ID'],
                'map' => fn (ExportLog $l) => [$l->id, (string) $l->created_at, $l->user?->name, $l->kind, implode(', ', $l->log_types ?? []),
                    $l->filters ?? [], $l->format, $l->row_count, $l->export_id],
            ],
            'corrections' => [
                'label' => 'Correction request log',
                'query' => fn () => CorrectionRequest::query()->with(['user', 'decider']),
                'date' => 'correction_requests.created_at', 'status' => 'status',
                'user' => $viaUser, 'search' => $byUserName,
                'columns' => ['ID', 'Requested', 'Employee', 'Work date', 'Requested change', 'Reason', 'Attachment', 'Status',
                    'Decided by', 'Decided at', 'Decision reason'],
                'map' => fn (CorrectionRequest $c) => [$c->id, (string) $c->created_at, $c->user?->name, $c->work_date?->toDateString(),
                    $c->requested_change ?? [], $c->reason, $c->attachment_path ? 'yes' : 'no', $c->status, $c->decider?->name,
                    (string) $c->decided_at, $c->decision_reason],
            ],
        ];
    }
}
