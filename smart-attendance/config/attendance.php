<?php

return [
    // Cookie that marks a phone/browser as a trusted device for an employee.
    'device_cookie' => 'device_token',
    'device_cookie_minutes' => 60 * 24 * 365,

    // Location driver behind App\Services\Location\LocationVerifier. Only "gps" exists; NFC/Bluetooth can be added later.
    'location_driver' => env('ATTENDANCE_LOCATION_DRIVER', 'gps'),

    // GPS spoofing signals (flags only, they never reject on their own). Office point, radius and accuracy are settings.
    'gps' => [
        'max_readings' => 10,
        'retry_window_minutes' => 15,
        'repeat_lookback_days' => 30,
        'repeat_attempts_threshold' => 3,   // same exact coordinates in this many earlier attempts of the same user
        'repeat_users_threshold' => 3,      // ... or used by this many other users
        'max_speed_mps' => 50,              // 180 km/h between two attempts is not possible on foot or in city traffic
        'speed_min_distance_m' => 500,      // ignore small jumps (GPS noise)
        'mock_user_agent_pattern' => '/fake ?gps|mock ?location|location ?changer/i',
    ],

    // Face verification (Phase 4). Thresholds live in the settings table; this is wiring only.
    'face' => [
        // browser (face code made on the phone, compared on the server: works on cPanel, default) | fake (tests only)
        // | http (Python service in /face-service, needs a VPS) | managed (stub)
        'driver' => env('FACE_DRIVER', 'browser'),
        'http' => [
            'url' => env('FACE_SERVICE_URL', 'http://127.0.0.1:8001'),
            'secret' => env('FACE_SERVICE_SECRET'),
            'timeout' => (float) env('FACE_SERVICE_TIMEOUT', 8),
            'connect_timeout' => (float) env('FACE_SERVICE_CONNECT_TIMEOUT', 2),
        ],
        // Private disk (storage/app/private): never publicly reachable. Paths are random.
        'disk' => env('FACE_DISK', 'local'),
        'max_upload_kb' => 5120,
        // Bump when the privacy notice text changes: everyone is asked to read it again before registering.
        'consent_version' => env('FACE_CONSENT_VERSION', '2026-12-v2'), // v2 (R27): kiosk identification added to the notice
        'retry_delay_seconds' => 30,
        'retry_tries' => 5,
        'photo_link_minutes' => 5,
    ],

    'liveness' => [
        // fake (tests/dev) | http (face-service /liveness) | managed (stub, see ManagedLivenessVerifier)
        'driver' => env('LIVENESS_DRIVER', 'fake'),
        'burst_min_frames' => 3,
        'burst_max_frames' => 5,
        'duplicate_hamming_distance' => 5, // perceptual hash bits that may differ and still count as the same picture
    ],

    // HR alerts for pending / rejected attempts (on/off, mode, recipients and throttle are settings, default OFF).
    'notifications' => [
        // Laravel notification channels, comma-separated: mail, database, or a channel class (e.g. a WhatsApp
        // channel later; it reads AttendanceNeedsReview::toText()). No provider is built in.
        'channels' => array_values(array_filter(array_map('trim', explode(',', (string) env('NOTIFY_CHANNELS', 'mail'))))),
        'digest_at' => env('NOTIFY_DIGEST_AT', '17:30'),   // daily_digest mode: when the scheduler sends the digest
        // Outage-pending attempts are re-checked from the queue first; HR hears about them only if still pending then.
        'outage_delay_minutes' => 10,
    ],

    'corrections' => [
        'max_days_back' => 31,             // how far back an employee may ask for a correction
        'attachment_max_kb' => 4096,
        'attachment_mimes' => 'pdf,jpg,jpeg,png',
    ],

    'exports' => [
        'disk' => env('EXPORT_DISK', 'local'), // private disk
        'ttl_hours' => 24,                     // download link lifetime, files deleted by exports:prune
        'pdf_max_rows' => 1000,                // larger sets: xlsx or csv only
        'sync_max_rows' => 2000,               // reports above this go to the queue
        // Left out of the attendance Excel / CSV only (rows, totals, headcount). They stay on every web page.
        'excel_excluded_emails' => ['annie@bluedale.com.my', 'lyndon@bluedale.com.my'],
    ],

    // Employee leave requests (switched on in Admin > Settings: leave_requests_enabled). Proof is required.
    'leave' => [
        'proof_max_kb' => 5120,  // per file; jpg / jpeg / png / pdf, checked by content; up to Leave::MAX_PROOFS files
        // "New leave request" goes to active Super Admins and HR Admins, plus these addresses (comma-separated) ...
        'notify_emails' => '',
        // ... and for Emergency leave also these.
        'emergency_notify_emails' => 'chang@bluedale.com.my, lyndon@bluedale.com.my',
        // The paper leave form (Updated: Jan-2021): its header and the companies an applicant ticks.
        'group_name' => 'Bluedale Group of Companies',
        'companies' => ['Bluedale Integrated (M) Sdn. Bhd.', 'Bluedale Media (M) Sdn. Bhd.', 'Bluedale Publishing (M) Sdn. Bhd.', 'BD Venture Sdn. Bhd.'],
        // Logos in public/images/companies, same order as companies.
        'company_logos' => ['integrated', 'media', 'publishing', 'venture'],
        // The office key holders an applicant can choose (matched on the user's name; shown as "Employee ID - Name").
        'key_holders' => ['Azhari', 'Chang', 'Asyiqin'],
        // "Dates qualified are based on 7 days notice": annual leave asked for later is flagged (not blocked) for HR.
        'notice_days' => 7,
        // R14 leave board: owners do not take annual leave. Default for a year without a saved row; HR can switch on.
        'not_eligible_emails' => ['annie@bluedale.com.my', 'lyndon@bluedale.com.my'],
    ],

    // R14 SOP videos (Admin > Leave > SOP videos): chunked upload from the browser, files on the private disk.
    'sop' => [
        'max_mb' => (int) env('SOP_MAX_MB', 500),   // largest video accepted
        'chunk_kb' => 1024,                          // upload piece size (kept under the PHP upload / post limits)
    ],

    // POST /attendance limits. Per IP is higher because a whole office can share one Wi-Fi address.
    'rate_limits' => [
        'per_user_per_minute' => (int) env('ATTENDANCE_RATE_PER_USER', 10),
        'per_ip_per_minute' => (int) env('ATTENDANCE_RATE_PER_IP', 120),
    ],

    'security' => [
        'admin_idle_minutes' => (int) env('ADMIN_IDLE_MINUTES', 30), // admin sessions end after this much inactivity
        'session_max_hours' => (int) env('SESSION_MAX_HOURS', 12),   // everyone signs in again after this (shared phones)
        // HTML Content-Security-Policy: 'enforce' (blocks) or 'report' (console warnings only). Switch: .env CSP_MODE + config:cache.
        'csp_mode' => env('CSP_MODE', 'enforce') === 'report' ? 'report' : 'enforce',
        'password_history' => 5,                                     // last N password hashes kept (no longer used to refuse a reuse)
        'max_image_pixels' => 4096 * 4096,                           // refuse to decode larger uploads (decompression bombs)
        // Roles with the short admin idle timeout. (Password length: setting password_min_length, the same for every role.)
        'admin_roles' => ['Super Admin', 'HR Admin'],
        // Account lockout after repeated failed logins (any IP), on top of the per-IP login throttle.
        'lockout_attempts' => 10,
        'lockout_minutes' => 15,
    ],

    // Fallback values. Super Admin can change these in Admin > Settings (stored in the settings table).
    'defaults' => [
        // full | gps_and_face | gps_only (used from Phase 3+; stored now so the choice is already configurable)
        'checkout_verification_mode' => 'full',
        'checkout_update_window_minutes' => 30,
        'min_work_minutes' => 10,
        'max_open_hours' => 20,
        'nonce_ttl_minutes' => 2,
        'breaks_enabled' => false,

        // GPS. Bluedale main office, Block F2, Dataran Prima, Petaling Jaya: 3.1167 N, 101.5955 E (given by Bluedale).
        // Speed over precision: 150 m / 150 m accepts a rough indoor fix at once. Tighten in Admin > GPS calibration if needed.
        'office_latitude' => 3.1167,
        'office_longitude' => 101.5955,
        'gps_radius_m' => 150,
        'gps_max_accuracy_m' => 150,
        'gps_max_attempts' => 3, // tries with poor accuracy before the scan goes to HR as pending_low_accuracy

        // Face (Phase 4). Score and quality are 0..1. Placeholders: tune with the real model and the test tool.
        'face_match_threshold' => 0.45, // browser driver: 1 - distance; 0.45 = face-api distance 0.55
        'face_min_quality' => 0.5,
        'face_max_attempts' => 3, // unclear selfies (no face, several faces, blurry) before HR review

        // Liveness (Phase 5). Separate from face matching: face match cannot tell a photo from a person.
        'liveness_min_score' => 0.7,
        'liveness_borderline_margin' => 0.1, // score below min + margin = borderline (check-out in gps_and_face mode re-checks)
        'liveness_challenge' => 'none',      // none | blink | turn_head
        'liveness_duplicate_days' => 30,     // reject a selfie that matches one of the employee's selfies from this period

        // HR notifications for pending / rejected attempts. OFF until HR switches them on in Settings.
        'notifications_enabled' => false,
        'notifications_mode' => 'instant',             // instant | daily_digest
        'notifications_recipient_role' => 'HR Admin',  // role whose active members (with review-attendance) are told
        'notifications_max_per_employee_per_day' => 1, // more alerts for the same person and day are not sent

        // Employees may appeal a pending / rejected scan from My attendance (same window as corrections). OFF by default.
        'appeals_enabled' => false,

        // Employees may request their own leave at /my-leave; HR approves on Leave records. OFF by default.
        'leave_requests_enabled' => false,

        // Per-stage scan timings in storage/logs/perf.log + Server-Timing header (durations only). OFF by default.
        'perf_timing_enabled' => false,
        // Asset-loan emails (Admin > Settings > Asset loans). Every default keeps the behaviour from before these settings.
        'loan_emails_enabled' => true,                                // OFF: in-app notices only, no loan email
        'loan_approval_email_recipients' => 'annie@bluedale.com.my',  // who gets "new borrow request"; empty = every approver
        'loan_review_link_days' => 2,                                 // the signed review link in that email expires after this
        'loan_due_soon_days' => 1,                                    // due-soon reminder this many days before (1 = "due tomorrow")
        'loan_overdue_reminder_interval_days' => 3,                   // days between overdue reminders (first one at once)
        'loan_overdue_reminder_max' => 5,                             // overdue reminders per loan; 0 = no limit
        // Extra addresses that also get the "new borrow request" email. No account needed; they get the email only
        // (approving still needs a login with approve-loans).
        'loan_notify_emails' => 'annie@bluedale.com.my, lyndon@bluedale.com.my, chang@bluedale.com.my, gilangeko70@gmail.com',
        // Approve / Reject buttons in that email work without login (personal signed link, expires, works once).
        'loan_email_approval_enabled' => true,
        // Low-stock flag: a category is "low" when this many or fewer items stay free.
        'loan_low_stock_at' => 1,

        // R14 scheduled report emails (Admin > Leave > Reports). Times are when the cPanel cron runs them; the page
        // warns when a run is missing after that time.
        'report_weekly_recipients' => 'lyndon@bluedale.com.my, annie@bluedale.com.my, chang@bluedale.com.my',
        'report_daily_recipients' => 'lyndon@bluedale.com.my, annie@bluedale.com.my, chang@bluedale.com.my',
        'report_weekly_time' => '09:00', // Mondays
        'report_daily_time' => '09:10',  // Monday to Friday, not on public holidays / company closed days
        'leave_low_balance_days' => 2,
        'unpaid_from' => null,           // Y-m-d: missing check-ins count as unpaid leave from this date (null = from each start date)   // weekly email: annual leave balance at or below this
        // R15 leave approval by email (Admin > Settings > Leave approval by email). Step 1 "HOD APPROVAL" goes to the
        // HODs, then step 2 "MANAGEMENT APPROVAL" to management; the first person to decide each step wins. The
        // applicant is never sent their own request. Both empty = off (HR decides in the app only, as before R15).
        'leave_hod_emails' => 'media3@bluedale.com.my, chang@bluedale.com.my',
        'leave_management_emails' => 'gilangeko70@gmail.com, annie@bluedale.com.my, lyndon@bluedale.com.my',
        'leave_year_rules' => [],        // per year: default_days, carry_max, carry_expires (Admin > Leave > Rules)

        // R27 kiosk check-in (Admin > Kiosks). Who is it: the best face of all active employees must score at least
        // kiosk_match_threshold AND be kiosk_match_margin ahead of the second best; one face, quality at least
        // kiosk_min_quality. OFF = pilot: every kiosk scan waits for HR (Review queue); the times are still saved.
        'kiosk_auto_verify' => false,
        'kiosk_match_threshold' => 0.55,
        'kiosk_match_margin' => 0.08,
        'kiosk_min_quality' => 0.6,
        'kiosk_unknown_limit' => 5,          // "not recognised" answers per kiosk in 2 minutes ...
        'kiosk_pause_seconds' => 60,         // ... then the kiosk pauses this long
        'kiosk_scans_per_employee_per_minute' => 4,

        // Every role. Never below 8; any characters (no upper/lower/number/symbol rule, no breach lookup).
        'password_min_length' => 8,

        // Payroll export (Admin > Payroll). Figures only: the multiplier is passed on, no pay is calculated.
        'payroll_period_start_day' => 1,               // 1-28: a pay period runs from this day to the day before it next month
        'payroll_overtime_threshold_minutes' => 480,   // worked minutes per day above this count as overtime
        'payroll_overtime_multiplier' => 1.5,          // exported as-is for the payroll system

        // Retention in days (Phase 8). Placeholders: agree the real periods with legal / HR (see docs/retention-table.md).
        'retention_selfie_days' => 90,               // daily attendance selfies and burst frames (files)
        'retention_gps_days' => 180,                 // raw GPS readings
        'retention_attempt_days' => 365,             // verification attempts (with their face / liveness / GPS rows)
        'retention_attendance_days' => 2555,         // attendance days and records (7 years, payroll / labour law)
        'retention_audit_days' => 2555,              // audit log
        'retention_leave_proof_days' => 2555,        // leave proof files (medical letters etc.), counted from the leave's last day
        'retention_replaced_biometric_days' => 30,   // registration photo + template after HR replaced the profile
        'leaver_biometric_days' => 30,               // after deactivation, the leaver's face data is deleted
    ],
];
