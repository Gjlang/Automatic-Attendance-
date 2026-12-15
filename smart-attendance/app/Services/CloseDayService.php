<?php

namespace App\Services;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Nightly close of a work date (attendance:close-day).
 *
 * For every active employee whose shift on $date is over and who has no attendance_days row for it:
 *   not a working day          -> nothing recorded
 *   holiday for their dept     -> holiday
 *   approved leave             -> on_leave
 *   attempt waiting for HR     -> pending_review (a failed verification never makes someone absent)
 *   otherwise                  -> absent
 * Open days past max_open_hours become missing_checkout.
 *
 * Idempotent: a user who already has a row for the date is skipped, so running it twice changes nothing.
 */
class CloseDayService
{
    public function __construct(private AttendanceService $attendance) {}

    /** @return array<string,int> counts per day_status written */
    public function close(CarbonInterface $date): array
    {
        $date = Carbon::parse($date->toDateString());
        [$rows, $counts] = $this->plan($date);

        foreach ($rows as $row) {
            AttendanceDay::create([
                'user_id' => $row['user']->id,
                'work_date' => $date,
                'opened_at' => null,
                'expected_end_at' => $row['expected_end_at'],
                'status' => 'no_scan',
                'day_status' => $row['day_status'],
            ]);
        }

        $counts['missing_checkout'] = $this->attendance->closeStaleDays();

        ActivityLogger::audit('attendance.close_day', null, null, $counts + ['date' => $date->toDateString()], 'Nightly close-day run');

        return $counts;
    }

    /**
     * What close() would do right now, without writing anything (no rows, no audit).
     *
     * @return array{counts: array<string,int>, rows: list<array{user: User, day_status: string, expected_end_at: Carbon}>, missing_checkout: Collection<int, AttendanceDay>}
     */
    public function preview(CarbonInterface $date): array
    {
        [$rows, $counts] = $this->plan(Carbon::parse($date->toDateString()));
        $stale = $this->attendance->staleDaysQuery()->with('user')->get();
        $counts['missing_checkout'] = $stale->count();

        return ['counts' => $counts, 'rows' => $rows, 'missing_checkout' => $stale];
    }

    /** Read-only: decide the day_status of every employee without a row for $date. */
    private function plan(Carbon $date): array
    {
        $rows = [];
        $counts = ['absent' => 0, 'holiday' => 0, 'on_leave' => 0, 'pending_review' => 0, 'skipped_shift_not_over' => 0];

        $users = User::permission('use-attendance')->active()->with('department')->get();

        foreach ($users as $user) {
            $schedule = $user->schedule($date);
            if (! $schedule || ! $schedule->isWorkingDay($date)) {
                continue; // weekend or day off: nothing to record
            }

            $shift = $schedule->shiftOn($date);
            if (now()->lt($shift['end'])) {
                $counts['skipped_shift_not_over']++; // a later run (23:59 / 04:00) picks it up

                continue;
            }

            if (AttendanceDay::where('user_id', $user->id)->whereDate('work_date', $date)->exists()) {
                continue; // checked in, or already closed by an earlier run
            }

            $status = match (true) {
                $this->isHoliday($user, $date) => 'holiday',
                $this->onLeave($user, $date) => 'on_leave',
                $this->hasAttemptWaitingForHr($user, $shift) => 'pending_review',
                default => 'absent',
            };

            if ($status === 'absent' && $date->toDateString() < (string) \App\Models\Setting::get('unpaid_from')) { // before HR's "Counts from" date: store nothing
                continue; // before unpaid leave counts (start date / Admin > Leave board > Rules): nothing stored
            }
            $rows[] = ['user' => $user, 'day_status' => $status, 'expected_end_at' => $shift['end']];
            $counts[$status]++;
        }

        return [$rows, $counts];
    }

    private function isHoliday(User $user, Carbon $date): bool
    {
        return Holiday::whereDate('date', $date)
            ->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', $user->department_id))
            ->exists();
    }

    private function onLeave(User $user, Carbon $date): bool
    {
        return Leave::where('user_id', $user->id)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $date)
            ->whereDate('end_date', '>=', $date)
            ->exists();
    }

    /** Any pending or rejected attempt around this shift is waiting for HR review. */
    private function hasAttemptWaitingForHr(User $user, array $shift): bool
    {
        return AttendanceAttempt::where('user_id', $user->id)
            ->whereBetween('server_time', [$shift['start']->copy()->subHours(4), $shift['end']])
            ->where(fn ($q) => $q->where('final_result', 'like', 'pending%')->orWhere('final_result', 'like', 'rejected%'))
            ->exists();
    }
}
