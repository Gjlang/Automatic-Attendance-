-- Database-level safeguard: the application user may INSERT and SELECT log rows, never change or delete them.
-- Run as a MySQL admin after `php artisan migrate`, replacing `attendance_app` / `attendance` with your user / database.
-- (Migrations must then run with a separate admin user, because the app user can no longer alter these tables.)

REVOKE UPDATE, DELETE ON attendance.audit_logs          FROM 'attendance_app'@'%';
REVOKE UPDATE, DELETE ON attendance.access_logs         FROM 'attendance_app'@'%';
REVOKE UPDATE, DELETE ON attendance.security_logs       FROM 'attendance_app'@'%';
REVOKE UPDATE, DELETE ON attendance.export_logs         FROM 'attendance_app'@'%';
REVOKE UPDATE, DELETE ON attendance.gps_readings        FROM 'attendance_app'@'%';
REVOKE UPDATE, DELETE ON attendance.face_verifications  FROM 'attendance_app'@'%';
REVOKE UPDATE, DELETE ON attendance.liveness_checks     FROM 'attendance_app'@'%';
REVOKE UPDATE, DELETE ON attendance.liveness_lab_tests  FROM 'attendance_app'@'%';

-- REVOKE only removes a table-level grant. If the user was granted ALL ON attendance.*, replace that with
-- explicit per-table grants first, e.g.:
--   REVOKE ALL PRIVILEGES ON attendance.* FROM 'attendance_app'@'%';
--   GRANT SELECT, INSERT, UPDATE, DELETE ON attendance.users TO 'attendance_app'@'%';   -- normal tables
--   GRANT SELECT, INSERT ON attendance.audit_logs TO 'attendance_app'@'%';               -- log tables
-- Note: Phase 8 retention purge needs DELETE on some log tables; give that to a separate purge user if used.
