<?php

namespace App\Support;

/**
 * One readable label and one badge colour for every status code shown to people
 * (attendance days, scan records, scan results, requests). Unknown codes still read well: "Pending verification".
 */
class Status
{
    private const LABELS = [
        'present_on_time' => 'Present (on time)',
        'present_late' => 'Present (late)',
        'on_leave' => 'Leave',
        'authorized_absence' => 'Authorised absence',
        'missing_checkout' => 'No check-out',
        'not_checked_in' => 'Not checked in',
        'absent' => UnpaidLeave::LABEL, // R14: a past working day without check-in (see UnpaidLeave)
        'pending_review' => 'Pending review',
        'location_permission_denied' => 'Location blocked',
        'retry_low_accuracy' => 'Weak GPS, retry',
        'retry_face' => 'Face not found, retry',
        'pending_kiosk_review' => 'Kiosk scan, waiting for HR', // R27 pilot
    ];

    private const GREEN = 'bg-green-50 text-green-800 ring-green-600/30';
    private const RED = 'bg-red-100 text-red-800 ring-red-600/40';
    private const AMBER = 'bg-amber-50 text-amber-900 ring-amber-600/40';
    private const SKY = 'bg-sky-50 text-sky-800 ring-sky-600/30';
    private const GRAY = 'bg-gray-100 text-gray-700 ring-gray-500/30';

    public static function label(?string $status): string
    {
        if ($status === null || $status === '') {
            return '-';
        }

        return self::LABELS[$status] ?? ucfirst(str_replace('_', ' ', $status));
    }

    public static function classes(?string $status): string
    {
        $s = (string) $status;

        return match (true) {
            $s === 'late' => 'bg-red-600 text-white ring-red-700/40',
            in_array($s, ['present', 'present_on_time', 'checked_out', 'approved', 'verified', 'completed', 'done', 'active'], true),
            str_ends_with($s, '_verified'), str_ends_with($s, '_passed') => self::GREEN,
            in_array($s, ['absent', 'rejected', 'location_permission_denied'], true), str_starts_with($s, 'rejected') => self::RED,
            in_array($s, ['on_leave', 'authorized_absence', 'holiday'], true) => self::SKY,
            in_array($s, ['missing_checkout', 'early_departure', 'present_late'], true) => 'bg-orange-50 text-orange-900 ring-orange-600/40',
            str_starts_with($s, 'pending'), str_starts_with($s, 'retry'), in_array($s, ['in_progress', 'open'], true) => self::AMBER,
            default => self::GRAY,
        };
    }
}
