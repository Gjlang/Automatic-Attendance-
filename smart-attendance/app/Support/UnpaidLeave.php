<?php

namespace App\Support;

use App\Models\PayPeriodLock;
use App\Models\Setting;
use App\Models\User;

/**
 * "Unpaid leave (no check-in)": a working day (not a weekend / day off, public holiday or approved leave) of an
 * active employee who has started and is not archived, with no check-in, no authorised absence and no approved
 * correction, decided only once the day is over. It is computed from attendance (status "absent"), never stored as a
 * leave record, and never uses annual leave. HR excuses a day through Corrections (authorised absence or a fixed
 * check-in), which removes it.
 */
class UnpaidLeave
{
    public const LABEL = 'Unpaid leave (no check-in)';

    public const SHORT = 'UL';

    public const EXPLAIN = 'A working day with no check-in (not a weekend, public holiday or approved leave) counts as '
        .'"unpaid leave (no check-in)" once the day is over. It does not use your annual leave. If you were working or '
        .'had permission, ask HR: they can fix the day with a correction or mark it as an authorised absence.';

    /**
     * First date a missing check-in can count as unpaid for this person: the later of their start date (join date /
     * account created) and the company-wide "counts from" date (Admin > Leave board > Rules, setting unpaid_from).
     */
    public static function since(User $user): string
    {
        return max($user->startDate(), (string) Setting::get('unpaid_from'));
    }

    /** True when the date lies in a locked pay period (Admin > Payroll): such days are never changed afterwards. */
    public static function isLocked(string $date): bool
    {
        // Read once per request / command (container instance, so tests and new requests start fresh).
        if (! app()->bound('unpaid.locked')) {
            app()->instance('unpaid.locked', PayPeriodLock::whereNull('unlocked_at')->get(['period_start', 'period_end'])
                ->map(fn ($l) => [$l->period_start->toDateString(), $l->period_end->toDateString()])->all());
        }
        foreach (app('unpaid.locked') as [$from, $to]) {
            if ($date >= $from && $date <= $to) {
                return true;
            }
        }

        return false;
    }

    /** After a lock / unlock in the same request. */
    public static function forgetLocks(): void
    {
        app()->forgetInstance('unpaid.locked');
    }
}
