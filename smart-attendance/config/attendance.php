<?php

return [
    // Cookie that marks a phone/browser as a trusted device for an employee.
    'device_cookie' => 'device_token',
    'device_cookie_minutes' => 60 * 24 * 365,

    // Toggle: give HR Admin the view-attendance-photos permission. Off by default (spec section 3).
    // Change in .env, then re-run: php artisan db:seed --class=RolePermissionSeeder
    'hr_can_view_photos' => (bool) env('ATTENDANCE_HR_CAN_VIEW_PHOTOS', false),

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
        // fake (tests/dev, deterministic) | http (Python service in /face-service) | managed (stub, see ManagedFaceVerifier)
        'driver' => env('FACE_DRIVER', 'fake'),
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
        'consent_version' => env('FACE_CONSENT_VERSION', '2026-12-v1'),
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
    ],

    // POST /attendance limits. Per IP is higher because a whole office can share one Wi-Fi address.
    'rate_limits' => [
        'per_user_per_minute' => (int) env('ATTENDANCE_RATE_PER_USER', 10),
        'per_ip_per_minute' => (int) env('ATTENDANCE_RATE_PER_IP', 120),
    ],

    'security' => [
        // TOTP 2FA for admin_roles. Off only for automated tests (phpunit.xml) or a throwaway local demo.
        'two_factor_required' => (bool) env('TWO_FACTOR_REQUIRED', true),
        'admin_idle_minutes' => (int) env('ADMIN_IDLE_MINUTES', 30), // admin sessions end after this much inactivity
        'password_history' => 5,                                     // last N passwords cannot be reused
        'max_image_pixels' => 4096 * 4096,                           // refuse to decode larger uploads (decompression bombs)
        // Roles that need a 12+ character password.
        'admin_roles' => ['Super Admin', 'HR Admin'],
        'admin_password_min' => 12,
        'password_min' => 8,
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

        // GPS (used from Phase 3). Placeholders until tested at the real office.
        'office_latitude' => null,
        'office_longitude' => null,
        'gps_radius_m' => 5,
        'gps_max_accuracy_m' => 10,
        'gps_max_attempts' => 3, // tries with poor accuracy before the scan goes to HR as pending_low_accuracy

        // Face (Phase 4). Score and quality are 0..1. Placeholders: tune with the real model and the test tool.
        'face_match_threshold' => 0.5,
        'face_min_quality' => 0.5,
        'face_max_attempts' => 3, // unclear selfies (no face, several faces, blurry) before HR review

        // Liveness (Phase 5). Separate from face matching: face match cannot tell a photo from a person.
        'liveness_min_score' => 0.7,
        'liveness_borderline_margin' => 0.1, // score below min + margin = borderline (check-out in gps_and_face mode re-checks)
        'liveness_challenge' => 'none',      // none | blink | turn_head
        'liveness_duplicate_days' => 30,     // reject a selfie that matches one of the employee's selfies from this period

        // Retention in days (Phase 8). Placeholders: agree the real periods with legal / HR (see docs/retention-table.md).
        'retention_selfie_days' => 90,               // daily attendance selfies and burst frames (files)
        'retention_gps_days' => 180,                 // raw GPS readings
        'retention_attempt_days' => 365,             // verification attempts (with their face / liveness / GPS rows)
        'retention_attendance_days' => 2555,         // attendance days and records (7 years, payroll / labour law)
        'retention_audit_days' => 2555,              // audit log
        'retention_replaced_biometric_days' => 30,   // registration photo + template after HR replaced the profile
        'leaver_biometric_days' => 30,               // after deactivation, the leaver's face data is deleted
    ],
];
