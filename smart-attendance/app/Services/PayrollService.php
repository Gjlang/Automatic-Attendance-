<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\Leave;
use App\Models\PayPeriodLock;
use App\Models\Setting;
use App\Models\User;
use App\Support\UnpaidLeave;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Payroll figures per employee per pay period, from attendance_days (same source and de-duplication as Reports).
 * Overtime threshold / multiplier are informational: no money is calculated here.
 * Column layout is a contract with the payroll system: see docs/payroll-export.md before changing it.
 */
class PayrollService
{
    /** Stable export columns, in order. Append new columns at the end only. */
    public const COLUMNS = [
        'period_start', 'period_end', 'employee_id', 'name', 'department',
        'days_worked', 'late_count', 'late_minutes', 'absent_days',
        'approved_leave_days', 'leave_days_by_type', 'authorised_absence_days', 'holiday_days',
        'pending_review_days', 'missing_checkout_days',
        'work_minutes', 'work_hours', 'overtime_minutes', 'overtime_hours', 'overtime_multiplier',
        'locked', 'locked_at',
        'ul_days',
    ];

    public function __construct(private ReportService $reports) {}

    /** The pay period containing $date (default today), from the payroll_period_start_day setting. */
    public function period(?CarbonInterface $date = null): array
    {
        $date = Carbon::parse(($date ?? today())->toDateString());
        $startDay = (int) Setting::get('payroll_period_start_day');

        $start = $date->copy()->day(1)->addDays($startDay - 1);
        if ($date->lt($start)) {
            $start = $start->subMonthNoOverflow();
        }

        return [$start, $start->copy()->addMonthNoOverflow()->subDay()];
    }

    /** Current period and the ones before it, newest first. */
    public function recentPeriods(int $count = 12): array
    {
        $periods = [$this->period()];
        while (count($periods) < $count) {
            $periods[] = $this->period(end($periods)[0]->copy()->subDay());
        }

        return $periods;
    }

    public function activeLock(Carbon $start, Carbon $end): ?PayPeriodLock
    {
        return PayPeriodLock::whereDate('period_start', $start)->whereDate('period_end', $end)
            ->whereNull('unlocked_at')->with('locker')->latest('id')->first();
    }

    /** Export rows: the lock-time snapshot when the period is locked (never recomputed; columns added later stay empty), live figures otherwise. */
    public function rows(Carbon $start, Carbon $end): array
    {
        $lock = $this->activeLock($start, $end);
        $rows = $lock ? $lock->snapshot : $this->compute($start, $end);

        return array_map(fn ($r) => $r + [
            'locked' => $lock ? 'yes' : 'no',
            'locked_at' => $lock?->locked_at->toDateTimeString() ?? '',
        ], $rows);
    }

    /** Live figures, without the lock columns. */
    public function compute(Carbon $start, Carbon $end): array
    {
        $days = $this->reports->days(['from' => $start->toDateString(), 'to' => $end->toDateString()])->groupBy('user_id');
        $threshold = (int) Setting::get('payroll_overtime_threshold_minutes');
        $multiplier = (string) Setting::get('payroll_overtime_multiplier');

        $users = User::permission('use-attendance')->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('archived_at')->orWhereDate('archived_at', '>=', $start)) // archived: until their archive date
            ->orWhereIn('id', $days->keys())
            ->with('department')->orderBy('name')->orderBy('id')->get();

        $leaves = Leave::where('status', 'approved')->whereIn('user_id', $users->pluck('id'))
            ->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start)
            ->get()->groupBy('user_id');

        return $users->map(function (User $u) use ($days, $leaves, $start, $end, $threshold, $multiplier) {
            $g = $days->get($u->id, collect());
            $late = $g->where('day_status', 'late');
            $worked = $g->whereNotNull('total_minutes');
            $workMinutes = (int) $worked->sum('total_minutes');
            $overtime = (int) $worked->sum(fn ($d) => max(0, (int) $d->total_minutes - $threshold));
            $onLeave = $g->where('day_status', 'on_leave');

            return [
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
                'employee_id' => (string) $u->employee_id,
                'name' => $u->name,
                'department' => (string) $u->department?->name,
                'days_worked' => $g->whereIn('day_status', ReportService::ATTENDED)->count(),
                'late_count' => $late->count(),
                'late_minutes' => (int) $late->sum(fn ($d) => $this->reports->lateMinutes($d) ?? 0),
                'absent_days' => $g->where('day_status', 'absent')->count(),
                'approved_leave_days' => $onLeave->count(),
                'leave_days_by_type' => $this->leaveByType($onLeave, $leaves->get($u->id, collect())),
                'authorised_absence_days' => $g->where('day_status', 'authorized_absence')->count(),
                'holiday_days' => $g->where('day_status', 'holiday')->count(),
                'pending_review_days' => $g->where('day_status', 'pending_review')->count(),
                'missing_checkout_days' => $g->where('day_status', 'missing_checkout')->count(),
                'work_minutes' => $workMinutes,
                'work_hours' => $this->hours($workMinutes),
                'overtime_minutes' => $overtime,
                'overtime_hours' => $this->hours($overtime),
                'overtime_multiplier' => $multiplier,
                // R20: unpaid leave = no check-in OR a check-in without check-out once the working hours ended.
                'ul_days' => $g->filter(fn ($d) => UnpaidLeave::status($d) === 'absent')->count(),
            ];
        })->values()->all();
    }

    public function lock(Carbon $start, Carbon $end, User $actor): PayPeriodLock
    {
        if ($this->activeLock($start, $end)) {
            throw ValidationException::withMessages(['period' => 'This pay period is already locked.']);
        }

        $lock = PayPeriodLock::create([
            'period_start' => $start, 'period_end' => $end,
            'locked_by' => $actor->id, 'locked_at' => now(),
            'snapshot' => $this->compute($start, $end),
        ]);
        ActivityLogger::audit('payroll.locked', $lock, null, ['period' => $this->label($start, $end)]);

        return $lock;
    }

    public function unlock(Carbon $start, Carbon $end, string $reason, User $actor): void
    {
        $lock = $this->activeLock($start, $end)
            ?? throw ValidationException::withMessages(['period' => 'This pay period is not locked.']);

        $lock->update(['unlocked_by' => $actor->id, 'unlocked_at' => now(), 'unlock_reason' => $reason]);
        ActivityLogger::audit('payroll.unlocked', $lock, ['locked' => true], ['locked' => false], $reason);
    }

    public function label(Carbon $start, Carbon $end): string
    {
        return $start->toDateString().'_'.$end->toDateString();
    }

    private function hours(int $minutes): string
    {
        return number_format($minutes / 60, 2, '.', '');
    }

    /** "annual:2;sick:1": each on_leave day attributed to the approved leave covering it. */
    private function leaveByType(Collection $onLeave, Collection $leaves): string
    {
        return $onLeave
            ->map(fn (AttendanceDay $d) => $leaves->first(fn ($l) => $d->work_date->between($l->start_date, $l->end_date))?->type ?? 'unknown')
            ->countBy()->sortKeys()
            ->map(fn ($n, $type) => "$type:$n")->join(';');
    }
}
