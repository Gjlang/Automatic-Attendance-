<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\EmployeeSchedule;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\User;
use App\Models\WorkSchedule;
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
    public const MAX_RANGE_DAYS = 31;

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
        $rows = $this->rows($from, $to, $f);

        $rows = $rows
            ->when($f['status'] ?? null, fn ($c, $s) => $s === 'checked_out'
                ? $c->where('checked_out', true)
                : $c->whereIn('status', self::STATUS_GROUPS[$s] ?? [$s]))
            ->when($f['verification'] ?? null, fn ($c, $v) => $c->filter(fn ($r) => match ($v) {
                'location_failed' => $r['location_failed'],
                'face_failed' => $r['face_failed'],
                'liveness_failed' => $r['liveness_failed'],
                default => $r['location_failed'] || $r['face_failed'] || $r['liveness_failed'],
            }))
            ->when(! empty($f['needs_review']), fn ($c) => $c->where('needs_review', true));

        $sort = in_array($f['sort'] ?? null, self::SORTS, true) ? $f['sort'] : 'name';
        $rows = $rows->sortBy([[$sort === 'department' ? 'department_name' : $sort, ($f['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc'], ['name', 'asc']])->values();

        $page = LengthAwarePaginator::resolveCurrentPage();

        return new LengthAwarePaginator($rows->forPage($page, $perPage)->values(), $rows->count(), $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
            'query' => array_filter($f, fn ($v) => $v !== null && $v !== ''),
        ]);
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
        $status = match (true) {
            $day !== null => $day->day_status ?? 'present',
            $onLeave => 'on_leave',
            $holiday => 'holiday',
            $schedule && ! $schedule->isWorkingDay($date) => 'off',
            default => 'not_checked_in',
        };

        $in = $day?->checkIn?->attempt;
        $out = $day?->checkOut?->attempt;
        $failed = fn (string $field, array $ok) => collect([$in, $out])->filter()
            ->contains(fn ($a) => $a->{$field} !== null && ! in_array($a->{$field}, $ok, true));

        return [
            'user_id' => $user->id,
            'name' => $user->name,
            'employee_id' => $user->employee_id,
            'department_name' => $user->department?->name ?? '',
            'date' => $date->toDateString(),
            'day_id' => $day?->id,
            'check_in' => $day?->checkIn?->server_time?->format('H:i'),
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
