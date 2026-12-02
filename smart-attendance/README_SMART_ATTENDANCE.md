# Smart Attendance System: starter (Phase 1 + 2)

Laravel code for the Smart Attendance System. Built from `PROMPT.md` (the full spec).

## What is inside

Phase 1, foundation
- Login (Laravel Breeze), public registration closed, accounts created by admins only
- Roles and permissions: Super Admin, HR Admin, Management, Employee
- Employee management (search, create, edit, deactivate), departments, work schedules
- Settings table (editable by Super Admin) and an append-only audit log (`ActivityLogger`)
- Artisan command to create a production admin: `php artisan attendance:make-admin email name`

Phase 2, QR and same-day morning/evening scan
- Printable permanent office QR (Admin > Office QR code)
- One page `/attendance` for both scans: morning = check-in, evening = check-out, automatically
- Login session lasts 30 days, so employees never retype a password for a normal scan
- Trusted device (cookie): the same phone in the evening needs no setup; a new phone is flagged for HR
- One workday record links check-in and check-out and calculates worked minutes
- Late / on time / early departure from the work schedule, using server time
- Rules: confirm if scanning within 10 minutes of check-in, update check-out within 30 minutes,
  open days older than 20 hours become "missing check-out", work past midnight works
- Replay protection (one-time nonce per page), rate limiting
- 20 feature tests in `tests/Feature/AttendanceFlowTest.php`

## Not built yet (next phases, see PROMPT.md section 13)

3 GPS geofence, 4 face registration/matching, 5 liveness, 6 admin dashboard, 7 corrections + reports + log export,
8 privacy and hardening, 9 pilot. Until phases 3-5 exist, check-in/out only records time and device,
so do NOT use this for real attendance yet.

## Install (on your own computer)

Needs PHP 8.3+, Composer, Node 20+.

    ./setup.sh smart-attendance
    cd smart-attendance
    php artisan test
    php artisan serve

Demo accounts (local only, password `password`): superadmin@example.com, hr@example.com,
manager@example.com, employee@example.com. Change or delete them before real use.

## Assumptions to confirm

- Working hours 09:00-18:00, Mon-Fri, 10 minutes grace (edit in Admin > Work schedules)
- Check-out strictness default: full (GPS + face + liveness from Phase 3-5)
- HR Admin does not see attendance photos or face data by default
- Time zone Asia/Kuala_Lumpur (APP_TIMEZONE in .env)
- Database: SQLite for development. For production switch DB_* in .env to MySQL.

## Known limits

This code was written without being able to install Laravel or run the tests in the build environment
(package registry blocked). PHP syntax was checked, but run `php artisan test` first and send any failure
to Claude Code or Claude to fix before continuing with Phase 3.
