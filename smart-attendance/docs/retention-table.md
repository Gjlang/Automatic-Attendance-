# Data retention table

> **DRAFT - LEGAL REVIEW REQUIRED.** Periods are placeholders. Set the agreed values in Admin > Settings > Data retention.
> `php artisan privacy:purge` applies them every night at 02:30 (`--dry-run` to preview). Nothing is purged for an
> employee on **legal hold**, or while a record waits for HR review or a correction request is pending.

| Data | Where | Default | Setting | How it is removed |
|---|---|---|---|---|
| Daily selfies and burst frames | private disk `face/selfies` | 90 days | `retention_selfie_days` | files deleted, path cleared (result row kept) |
| Raw GPS readings | `gps_readings` | 180 days | `retention_gps_days` | rows deleted |
| Verification attempts (+ their face, liveness, GPS rows) | `attendance_attempts` | 365 days | `retention_attempt_days` | rows deleted (selfie files first) |
| Attendance days and records | `attendance_days`, `attendance_records` | 7 years | `retention_attendance_days` | rows deleted |
| Audit log | `audit_logs` | 7 years | `retention_audit_days` | rows deleted |
| Leave proof files | `storage/app/private/leave-proofs` | 7 years after the leave ends | `retention_leave_proof_days` | files deleted, leave kept |
| Face profile replaced by HR | `face_profiles` + registration photo | 30 days after replacement | `retention_replaced_biometric_days` | template wiped, photo deleted, row records the deletion |
| Leaver's face data (template, registration photo, all selfies) | as above | 30 days after deactivation | `leaver_biometric_days` | as above; Super Admin can do it immediately |
| Export files | private disk `exports` | 24 hours | `attendance.exports.ttl_hours` | `exports:prune` hourly |
| Access, security, export logs | log tables | kept (no automatic purge yet) | - | decide a period; add to the purge |
| Backups | backup storage | _decide_ | - | rotate; biometric data in backups follows the same limits |

Each purge run writes a summary line (`privacy.purge`) to the audit log.
