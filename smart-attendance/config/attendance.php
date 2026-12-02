<?php

return [
    // Cookie that marks a phone/browser as a trusted device for an employee.
    'device_cookie' => 'device_token',
    'device_cookie_minutes' => 60 * 24 * 365,

    // Toggle: give HR Admin the view-attendance-photos permission. Off by default (spec section 3).
    // Change in .env, then re-run: php artisan db:seed --class=RolePermissionSeeder
    'hr_can_view_photos' => (bool) env('ATTENDANCE_HR_CAN_VIEW_PHOTOS', false),

    'security' => [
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
    ],
];
