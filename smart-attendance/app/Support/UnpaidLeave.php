<?php

namespace App\Support;

use App\Models\AttendanceDay;
use App\Models\PayPeriodLock;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\CarbonInterface;

/**
 * "Unpaid leave": a working day (not a weekend / day off, public holiday or approved leave) of an active employee
 * who has started and is not archived, with no check-in OR a check-in but no check-out, no authorised absence and no
 * approved correction, decided once the working hours are over (the schedule's end time; today too). It is computed from attendance (status "absent"), never stored as a
 * leave record, and never uses annual leave. HR excuses a day through Corrections (authorised absence or a fixed
 * check-in), which removes it.
 */
class UnpaidLeave
{
    public const LABEL = 'Unpaid leave (no check-in / check-out)';

    public const SHORT = 'UL';

    public const EXPLAIN = 'A working day without a check-in, or with a check-in but no check-out (not a weekend, public '
        .'holiday or approved leave), counts as "unpaid leave" once the working hours are over. It does not use your annual leave. If you were working or '
        .'had permission, ask HR: they can fix the day with a correction or mark it as an authorised absence.';

    /**
     * First date a missing check-in can count as unpaid for this person: the later of their start date (join date /
     * account created) and the company-wide "counts from" date (Admin > Leave board > Rules, setting unpaid_from).
     */
    public static function since(User $user): string
    {
        return max($user->startDate(), (string) Setting::get('unpaid_from'));
    }

    /** The working hours of $date are over: after the schedule's end time (also today); without a schedule, from the next day. */
    public static function dayOver(CarbonInterface $date, ?WorkSchedule $schedule): bool
    {
        return $schedule ? now()->gte($schedule->shiftOn($date)['end']) : $date->lt(today());
    }

    /**
     * Checked in but never checked out (a normal, late or stale "missing check-out" day): unpaid once the day is over.
     * Not when HR confirmed the day as present / late by hand (Change status stores status "confirmed").
     */
    public static function noCheckOut(?AttendanceDay $day, ?string $status): bool
    {
        return $day !== null && $day->check_in_record_id && ! $day->check_out_record_id && $day->status !== 'confirmed'
            && in_array($status, ['present', 'late', 'missing_checkout'], true);
    }

    /** A stored day's status for reports: a day checked in but never checked out counts as unpaid ("absent") once over. */
    public static function status(AttendanceDay $day): ?string
    {
        if (! self::noCheckOut($day, $day->day_status) || ! $day->user) {
            return $day->day_status;
        }
        $date = $day->work_date;
        $schedule = $day->user->schedule($date);

        return self::dayOver($date, $schedule) && $date->toDateString() >= self::since($day->user)
            && (! $schedule || $schedule->isWorkingDay($date)) ? 'absent' : $day->day_status;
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
