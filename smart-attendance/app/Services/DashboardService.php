<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\EmployeeSchedule;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Support\UnpaidLeave;
use Carbon\CarbonPeriod;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Admin dashboard data: one row per (employee, date), built with a fixed number of queries (no N+1).
 * Employees without an attendance_days row are classified as on_leave / holiday / off / not_checked_in.
 *
 * shortcut: rows are built and paginated in memory (range capped at MAX_RANGE_DAYS). Fine for a few thousand
 * employees; move the classification into SQL if the company grows far beyond that.
 */
class DashboardService
{
    /** Longest date range for the page, print and export (validated in AttendanceFilterRequest, capped here too). */
    public const MAX_RANGE_DAYS = 62;

    /** Card / filter groups. present = attended (on time, late, or forgot to check out). */
    public const STATUS_GROUPS = [
        'present' => ['present', 'late', 'missing_checkout'],
        'late' => ['late'],
        'absent' => ['absent'],
        'not_checked_in' => ['not_checked_in'],
        'pending' => ['pending_review'],
        'on_leave' => ['on_leave', 'authorized_absence'],
        'holiday' => ['holiday'],
        'missing_checkout' => ['missing_checkout'],
    ];

    /** Every value the Status filter accepts. rejected = the check-in scan was rejected (the day waits for review). */
    public const STATUS_FILTERS = ['present', 'late', 'absent', 'not_checked_in', 'checked_out', 'pending', 'rejected', 'on_leave', 'holiday', 'missing_checkout', 'off'];

    public const VERIFICATION_FILTERS = ['location_failed', 'face_failed', 'liveness_failed', 'any_failed'];

    public const SORTS = ['name', 'department', 'date', 'check_in', 'check_out', 'status'];

    /** Today's counts (cached 30 s). */
    public function overview(?Carbon $date = null): array
    {
        $date = ($date ?? today())->copy()->startOfDay();

        return Cache::remember('dashboard.overview.'.$date->toDateString(), 30, function () use ($date) {
            $rows = $this->rows($date, $date, []);
            $count = fn (string $group) => $rows->whereIn('status', self::STATUS_GROUPS[$group])->count();

            $counts = [
                'total' => $rows->count(),
                'present' => $count('present'),
                'late' => $count('late'),
                'absent' => $count('absent'),
                'not_checked_in' => $count('not_checked_in'),
                'checked_out' => $rows->where('checked_out', true)->count(),
                'pending' => $count('pending'),
                'on_leave' => $count('on_leave'),
                'holiday' => $count('holiday'),
                'off' => $rows->where('status', 'off')->count(),
            ];
            // Leave, holidays and days off are not expected, so they never count against the percentage.
            $expected = $counts['total'] - $counts['on_leave'] - $counts['holiday'] - $counts['off'];
            $counts['attendance_pct'] = $expected > 0 ? round($counts['present'] / $expected * 100, 1) : null;
            $counts['date'] = $date->toDateString();
            $counts['generated_at'] = now()->toDateTimeString();

            return $counts;
        });
    }

    /** Filtered, sorted, paginated table rows. Filters keep their values in the pagination links. */
    public function table(array $f, int $perPage = 25): LengthAwarePaginator
    {
        [$from, $to] = $this->range($f);
        $rows = $this->filterRows($this->rows($from, $to, $f), $f);

        $sort = in_array($f['sort'] ?? null, self::SORTS, true) ? $f['sort'] : null;
        $field = $sort === 'department' ? 'department_name' : ($sort ?? 'name');
        $dir = ($f['dir'] ?? 'asc') === 'desc' ? -1 : 1;
        $rows = match (true) {
            // One day, no sort chosen: arrival order (who came first), the rest below.
            $sort === null && $from->eq($to) => self::arrivalOrder($rows),
            default => $rows->sortBy([fn ($a, $b) => $dir * (is_string($a[$field]) || is_string($b[$field])
                ? strcasecmp((string) $a[$field], (string) $b[$field]) : $a[$field] <=> $b[$field]), self::byName(...)])->values(),
        };

        $page = LengthAwarePaginator::resolveCurrentPage();

        return new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'query' => array_filter($f, fn ($v) => $v !== null && $v !== ''),
        ]);
    }

    /** Rows without a check-in, in this order under the checked-in ones. */
    public const NOT_IN_ORDER = ['not_checked_in', 'absent', 'on_leave', 'authorized_absence', 'holiday', 'off'];

    /**
     * One day's rows by first check-in (earliest first; ties by name), then everyone without a check-in grouped by
     * status (NOT_IN_ORDER) and name. Used by the dashboard's one-day list and the Excel "Daily" tab.
     */
    public static function arrivalOrder(Collection $rows): Collection
    {
        [$in, $out] = $rows->partition(fn ($r) => $r['check_in_at'] !== null);
        $rank = array_flip(self::NOT_IN_ORDER);

        return $in->sortBy([['check_in_at', 'asc'], self::byName(...)])
            ->concat($out->sortBy([fn ($a, $b) => ($rank[$a['status']] ?? 99) <=> ($rank[$b['status']] ?? 99), self::byName(...)]))
            ->values();
    }

    /** Names A-Z ignoring upper / lower case ("azhari" sorts with "Azman", not after "Zul"). */
    public static function byName(array $a, array $b): int
    {
        return strcasecmp((string) $a['name'], (string) $b['name']);
    }

    /** Status / verification / needs-review filters on built rows (search and department are applied in rows()). */
    public function filterRows(Collection $rows, array $f): Collection
    {
        return $rows
            ->when($f['status'] ?? null, fn ($c, $s) => match ($s) {
                'checked_out' => $c->where('checked_out', true),
                'rejected' => $c->where('record_status', 'rejected'),
                default => $c->whereIn('status', self::STATUS_GROUPS[$s] ?? [$s]),
            })
            ->when($f['verification'] ?? null, fn ($c, $v) => $c->filter(fn ($r) => match ($v) {
                'location_failed' => $r['location_failed'],
                'face_failed' => $r['face_failed'],
                'liveness_failed' => $r['liveness_failed'],
                default => $r['location_failed'] || $r['face_failed'] || $r['liveness_failed'],
            }))
            ->when(! empty($f['needs_review']), fn ($c) => $c->where('needs_review', true));
    }

    /**
     * Quick date ranges, label => [from, to]. Weeks start on Monday; "this" ranges end today.
     *
     * @return array<string, array{0: Carbon, 1: Carbon}>
     */
    public static function presets(?Carbon $today = null): array
    {
        $t = ($today ?? today())->copy()->startOfDay();
        $lastWeek = $t->copy()->subWeek()->startOfWeek();
        $lastMonth = $t->copy()->subMonthNoOverflow()->startOfMonth();

        return [
            'Today' => [$t->copy(), $t->copy()],
            'Yesterday' => [$t->copy()->subDay(), $t->copy()->subDay()],
            'This week' => [$t->copy()->startOfWeek(), $t->copy()],
            'Last week' => [$lastWeek, $lastWeek->copy()->endOfWeek()->startOfDay()],
            'Last 7 days' => [$t->copy()->subDays(6), $t->copy()],
            'This month' => [$t->copy()->startOfMonth(), $t->copy()],
            'Last month' => [$lastMonth, $lastMonth->copy()->endOfMonth()->startOfDay()],
        ];
    }

    /**
     * One month as a grid for the print / month export: employees matching the filters, a cell per day, and the
     * Monthly report's counts (ReportService::tally, so the numbers match Reports). With a status / verification /
     * needs-review filter, employees with at least one matching day that month are included (all their days shown).
     * Accounts without the Employee role (admins who may scan) are left out when they have no attendance that month,
     * so the sheet has no rows of zeros for office staff who never scan. Employees are always listed.
     * Queries: the same fixed set as rows() plus one for the stored days and one for the Employee role.
     *
     * @return array{from: Carbon, to: Carbon, dates: list<Carbon>, employees: Collection, totals: array<string, int>}
     */
    public function month(array $f, Carbon $month, ReportService $reports, bool $forExport = false): array
    {
        $grid = $this->grid($f, $month->copy()->startOfMonth()->startOfDay(), $month->copy()->endOfMonth()->startOfDay(), $reports);
        if ($forExport) {
            $grid['employees'] = $this->exportable($grid['employees']);
        }

        return $grid + [
            'totals' => [
                'Employees' => $grid['employees']->count(),
                'Days present (all employees)' => $grid['employees']->sum(fn ($e) => $e['summary']['attended']),
                'Unpaid leave days (no check-in / check-out)' => $grid['employees']->sum(fn ($e) => $e['summary']['absent']),
                'Not checked in yet (today)' => $grid['employees']->sum(fn ($e) => collect($e['cells'])
                    ->filter(fn ($c, $date) => $c['status'] === 'not_checked_in' && $date === today()->toDateString())->count()),
            ],
        ];
    }

    /** Drops attendance.exports.excel_excluded_emails (Excel / CSV only; web pages and print keep everyone). */
    public function exportable(Collection $items): Collection
    {
        $skip = array_map('strtolower', config('attendance.exports.excel_excluded_emails', []));

        return $items->reject(fn ($r) => in_array(strtolower((string) $r['email']), $skip, true))->values();
    }

    /**
     * Any date range as a grid (month print / export, and the page's grid view): one row per employee, a cell per day.
     * Same employee rules as month() describes.
     *
     * @return array{from: Carbon, to: Carbon, dates: list<Carbon>, employees: Collection}
     */
    public function grid(array $f, Carbon $from, Carbon $to, ReportService $reports): array
    {
        $rows = $this->rows($from, $to, $f);
        $stored = $reports->days(['from' => $from->toDateString(), 'to' => $to->toDateString()]
            + array_filter(['department_id' => $f['department_id'] ?? null]))->groupBy('user_id');
        $matching = $this->filterRows($rows, $f)->pluck('user_id')->unique();
        $employeeRole = User::whereIn('id', $matching)->whereHas('roles', fn ($q) => $q->where('name', 'Employee'))->pluck('id')->flip();
        $ids = $matching->filter(fn ($id) => $employeeRole->has($id) || $stored->has($id))->flip();

        $employees = $rows->filter(fn ($r) => $ids->has($r['user_id']))->groupBy('user_id')
            ->map(function (Collection $days, $userId) use ($stored, $reports) {
                $first = $days->first();

                return [
                    'name' => $first['name'], 'employee_id' => $first['employee_id'], 'department' => $first['department_name'],
                    'user_id' => $userId, 'email' => $first['email'], 'since' => $first['since'],
                    'cells' => $days->keyBy('date')->map(fn ($r) => [
                        'in' => $r['check_in'], 'out' => $r['check_out'],
                        'status' => $r['status'], 'minutes' => $r['total_minutes'], 'needs_review' => $r['needs_review'],
                        'mark' => match ($r['status']) { 'on_leave', 'authorized_absence' => 'L', 'holiday' => 'H', 'absent' => UnpaidLeave::SHORT, default => null },
                        'shade' => in_array($r['status'], ['off', 'on_leave', 'authorized_absence', 'holiday'], true)
                            || Carbon::parse($r['date'])->isWeekend(),
                    ])->all(),
                    // Present / late from stored days (as in Reports); unpaid and leave from the same cells the grid
                    // shows, so a day without a nightly-close row still counts.
                    'summary' => array_merge($reports->tally($stored->get($userId, collect())), [
                        'absent' => $days->where('status', 'absent')->count(),
                        'leave' => $days->whereIn('status', ['on_leave', 'authorized_absence'])->count()]),
                ];
            })
            ->sortBy([self::byName(...), ['employee_id', 'asc']])->values();

        return [
            'from' => $from,
            'to' => $to,
            'dates' => collect(CarbonPeriod::create($from, $to))->map(fn ($d) => $d->copy())->all(),
            'employees' => $employees,
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public function range(array $f): array
    {
        $from = ! empty($f['from']) ? Carbon::parse($f['from'])->startOfDay() : today();
        $to = ! empty($f['to']) ? Carbon::parse($f['to'])->startOfDay() : $from->copy();
        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }
        if ($from->diffInDays($to) >= self::MAX_RANGE_DAYS) {
            $to = $from->copy()->addDays(self::MAX_RANGE_DAYS - 1);
        }

        return [$from, $to];
    }

    /** @return Collection<int, array> */
    public function rows(Carbon $from, Carbon $to, array $f): Collection
    {
        $users = User::permission('use-attendance')
            ->where('status', 'active')
            // Archived employees stay in ranges that start on or before their archive date (old months), up to that date.
            ->where(fn ($q) => $q->whereNull('archived_at')->orWhereDate('archived_at', '>=', $from))
            ->with(['department', 'workSchedule'])
            ->when($f['q'] ?? null, fn ($q, $term) => $q->where(fn ($w) => $w
                ->where('name', 'like', "%{$term}%")->orWhere('employee_id', 'like', "%{$term}%")))
            ->when($f['department_id'] ?? null, fn ($q, $d) => $q->where('department_id', $d))
            ->get();
        $ids = $users->pluck('id');
        $toEnd = $to->toDateString().' 23:59:59';

        $days = AttendanceDay::with(['checkIn.attempt', 'checkOut.attempt'])
            ->whereIn('user_id', $ids)
            ->whereBetween('work_date', [$from->toDateString(), $toEnd])
            ->orderBy('id')
            ->get()
            ->keyBy(fn ($d) => $d->user_id.'|'.$d->work_date->toDateString()); // latest row of a date wins

        $flagged = AttendanceRecord::whereIn('attendance_day_id', $days->pluck('id'))
            ->where('needs_review', true)->whereNull('reviewed_at')->whereNull('superseded_at')
            ->pluck('attendance_day_id')->flip();

        $leaves = Leave::whereIn('user_id', $ids)->where('status', 'approved')
            ->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)
            ->get()->groupBy('user_id');
        $holidays = Holiday::whereBetween('date', [$from->toDateString(), $toEnd])->get()
            ->groupBy(fn ($h) => $h->date->toDateString());
        $history = EmployeeSchedule::with('workSchedule')->whereIn('user_id', $ids)
            ->whereDate('effective_from', '<=', $to)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', $from))
            ->get()->groupBy('user_id');
        $default = WorkSchedule::where('is_default', true)->first();

        $rows = collect();
        foreach (CarbonPeriod::create($from, $to) as $date) {
            $key = $date->toDateString();
            foreach ($users as $user) {
                if ($user->archived_at && $key > $user->archived_at->toDateString()) {
                    continue;
                }
                $day = $days->get($user->id.'|'.$key);
                $schedule = $this->scheduleOn($user, $date, $history->get($user->id), $default);
                $rows->push($this->row($user, $date, $day, $schedule,
                    (bool) $leaves->get($user->id)?->contains(fn ($l) => $date->between($l->start_date, $l->end_date)),
                    (bool) $holidays->get($key)?->contains(fn ($h) => $h->department_id === null || $h->department_id === $user->department_id),
                    $day && $flagged->has($day->id)));
            }
        }

        return $rows;
    }

    private function row(User $user, Carbon $date, ?AttendanceDay $day, ?WorkSchedule $schedule, bool $onLeave, bool $holiday, bool $flagged): array
    {
        $key = $date->toDateString();
        $over = UnpaidLeave::dayOver($date, $schedule);
        $status = match (true) {
            // Leave approved after the nightly close wrote "absent": the day is leave (a locked pay period keeps its value).
            $day !== null && $day->day_status === 'absent' && ! $day->check_in_record_id && $onLeave && ! UnpaidLeave::isLocked($key) => 'on_leave',
            $day !== null => $day->day_status ?? 'present',
            // Leave covers working days only: a weekend or holiday inside a leave stays H / off, not L.
            $holiday => 'holiday',
            $schedule && ! $schedule->isWorkingDay($date) => 'off',
            $onLeave => 'on_leave',
            // The working hours are over with no check-in, from the start date on: unpaid leave, shown as "absent".
            // Before the end time today it stays "not checked in" (see UnpaidLeave).
            $over && $key >= UnpaidLeave::since($user) => 'absent',
            default => 'not_checked_in',
        };
        // Checked in but no check-out once the working hours are over: unpaid leave too (the check-in time is kept).
        if (UnpaidLeave::noCheckOut($day, $status) && $over && $key >= UnpaidLeave::since($user) && ! $onLeave && ! $holiday
            && (! $schedule || $schedule->isWorkingDay($date))) {
            $status = 'absent';
        }

        $in = $day?->checkIn?->attempt;
        $out = $day?->checkOut?->attempt;
        $failed = fn (string $field, array $ok) => collect([$in, $out])->filter()
            ->contains(fn ($a) => $a->{$field} !== null && ! in_array($a->{$field}, $ok, true));

        return [
            'user_id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'since' => UnpaidLeave::since($user), // join date / account created / company "counts from": no unpaid days before it
            'employee_id' => $user->employee_id,
            'department_name' => $user->department?->name ?? '',
            'date' => $date->toDateString(),
            'day_id' => $day?->id,
            'check_in' => $day?->checkIn?->server_time?->format('H:i'),
            'check_in_at' => $day?->checkIn?->server_time?->format('Y-m-d H:i:s'), // arrival order (seconds break minute ties)
            // Minutes after the shift start, only when the day is marked late (the grace period decides "late").
            'late_minutes' => $status === 'late' && $schedule && $day?->checkIn?->server_time
                ? max(0, (int) $schedule->shiftOn($date)['start']->diffInMinutes($day->checkIn->server_time, false)) : null,
            'check_out' => $day?->checkOut?->server_time?->format('H:i'),
            'checked_out' => (bool) ($day?->check_out_record_id && $day->status === 'closed'),
            'total_minutes' => $day?->total_minutes,
            'status' => $status,
            'record_status' => $day?->checkIn?->status,
            'location' => [$in?->location_result, $out?->location_result],
            'face' => [$in?->face_result, $out?->face_result],
            'liveness' => [$in?->liveness_result, $out?->liveness_result],
            'location_failed' => $failed('location_result', ['location_verified', 'not_required']),
            'face_failed' => $failed('face_result', ['face_verified', 'not_required', 'not_run']),
            'liveness_failed' => $failed('liveness_result', ['liveness_passed', 'not_required', 'not_run']),
            'needs_review' => $flagged,
        ];
    }

    private function scheduleOn(User $user, Carbon $date, ?Collection $history, ?WorkSchedule $default): ?WorkSchedule
    {
        $period = $history?->filter(fn ($p) => $p->effective_from->lte($date) && (! $p->effective_to || $p->effective_to->gte($date)))
            ->sortByDesc('effective_from')->first();

        return $period?->workSchedule ?? $user->workSchedule ?? $default;
    }

    // ---------- charts ----------

    /** Attendance rate per day for the last $days days (from close-day rows and live check-ins). */
    public function attendanceRateByDay(int $days = 30): Collection
    {
        $from = today()->subDays($days - 1);
        $stats = AttendanceDay::query()
            ->selectRaw("DATE(work_date) as d,
                SUM(CASE WHEN day_status IN ('present','late','missing_checkout') THEN 1 ELSE 0 END) as attended,
                SUM(CASE WHEN day_status NOT IN ('on_leave','holiday') OR day_status IS NULL THEN 1 ELSE 0 END) as expected")
            ->whereBetween('work_date', [$from->toDateString(), today()->toDateString().' 23:59:59'])
            ->groupBy(DB::raw('DATE(work_date)'))
            ->get()->keyBy('d');

        return collect(CarbonPeriod::create($from, today()))->map(function ($date) use ($stats) {
            $s = $stats->get($date->toDateString());

            return [
                'label' => $date->format('d M'),
                'value' => $s && $s->expected > 0 ? round($s->attended / $s->expected * 100, 1) : null,
            ];
        })->values();
    }

    public function lateByDepartment(int $days = 30): Collection
    {
        return AttendanceDay::query()
            ->join('users', 'users.id', '=', 'attendance_days.user_id')
            ->leftJoin('departments', 'departments.id', '=', 'users.department_id')
            ->where('attendance_days.day_status', 'late')
            ->whereBetween('attendance_days.work_date', [today()->subDays($days - 1)->toDateString(), today()->toDateString().' 23:59:59'])
            ->groupBy('departments.name')
            ->orderByDesc(DB::raw('COUNT(*)'))
            ->selectRaw("COALESCE(departments.name, 'No department') as label, COUNT(*) as value")
            ->get()
            ->map(fn ($r) => ['label' => $r->label, 'value' => (int) $r->value]);
    }
}
