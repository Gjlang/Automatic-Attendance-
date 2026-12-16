<?php

namespace App\Services;

use App\Exports\AttendanceWorkbook;
use App\Models\Department;
use App\Support\UnpaidLeave;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The month Excel of the attendance dashboard ("Whole month: Excel"): tab Monthly (In / Out per day, summary, red
 * "UL" cells for unpaid leave (no check-in)) and tab Daily (one day in arrival order). Used by the Excel button and
 * by the 09:10 weekday email (reports:daily-attendance), so both give exactly the same file.
 */
class AttendanceExcelService
{
    public function __construct(private DashboardService $dashboard, private ReportService $reports) {}

    /** The report array ExportService::downloadReport and AttendanceWorkbook take. CSV ($xlsx false): Monthly only. */
    public function month(array $filters, Carbon $month, bool $details, bool $xlsx = true, ?Carbon $day = null): array
    {
        $grid = $this->dashboard->month($filters, $month, $this->reports, forExport: true);
        $dates = collect($grid['dates'])->map->toDateString();
        $workdays = collect($grid['dates'])->reject->isWeekend()->map->toDateString()->flip();
        $today = today()->toDateString();
        $printed = now('Asia/Kuala_Lumpur')->format('d M Y');
        $described = $this->describe($filters, $details);
        // Unpaid leave (no check-in), per employee: indexes of the days. A working day (not a weekend, holiday or
        // approved leave, schedule says working) with no check-in, from the employee's "since" date (start date /
        // Leave board "Counts from"), up to the archive date, and only once the day is over (before today).
        $ul = $grid['employees']->map(fn ($e) => $dates->keys()->filter(function ($k) use ($e, $dates, $workdays, $today) {
            $d = $dates[$k];

            return $workdays->has($d) && $d >= (string) $e['since'] && $d < $today
                && in_array($e['cells'][$d]['status'] ?? null, ['absent', 'not_checked_in'], true);
        })->values()->all())->all();
        // Cell text: the time in, else UL (red) / "Not yet" (today, no check-in so far) / L / H; never "UL" outside the rule.
        $cell = fn ($e, int $i, int $k, string $d) => $e['cells'][$d]['in'] ?? match (true) {
            in_array($k, $ul[$i], true) => UnpaidLeave::SHORT,
            $d === $today && ($e['cells'][$d]['status'] ?? null) === 'not_checked_in' => 'Not yet',
            ($e['cells'][$d]['mark'] ?? null) === UnpaidLeave::SHORT => '',
            default => $e['cells'][$d]['mark'] ?? '',
        };

        return [
            'type' => 'attendance_month',
            'sheet' => $xlsx ? AttendanceWorkbook::class : null, // tabs Monthly + Daily, coloured; CSV = Monthly, plain
            'daily' => $xlsx ? $this->daily($filters, $month, $grid['employees'], $printed, $described, $day) : null,
            'filename' => self::fileName($month),
            'printed' => $printed,
            'title' => 'Monthly attendance '.$month->format('F Y'),
            'generated_at' => now()->toDateTimeString(),
            'raw_filters' => self::rawFilters($filters, $month),
            'filters' => ['Month' => $month->format('F Y')] + $described,
            'columns' => array_merge(['No.', 'Employee', 'Employee ID', 'Department'],
                collect($grid['dates'])->flatMap(fn (Carbon $d) => [$d->format('d D').' In', $d->format('d D').' Out'])->all(),
                ['Present', 'Late', 'Unpaid (UL)', 'Leave']),
            'rows' => $grid['employees']->map(fn ($e, $i) => array_merge([$i + 1, $e['name'], $e['employee_id'], $e['department']],
                $dates->flatMap(fn ($d, $k) => [$cell($e, $i, $k, $d), $e['cells'][$d]['out'] ?? ''])->all(),
                [$e['summary']['attended'], $e['summary']['late'], count($ul[$i]), $e['summary']['leave']])),
            'totals' => array_replace($grid['totals'], ['Unpaid leave days (no check-in)' => array_sum(array_map('count', $ul))]),
            'user_ids' => $grid['employees']->pluck('user_id')->all(), // the 09:10 email lists exactly these people
            // Red cells (Excel only): per row, the indexes of unpaid days (no check-in). A working day (not a weekend,
            // holiday or approved leave, schedule says working) with no check-in, from the start date, up to the
            // archive date (no cell after it), and over (before today) or marked absent by close-day. See UnpaidLeave.
            'absent' => $ul,
        ];
    }

    /**
     * The "Daily" tab: one day of the exported month, the same employees as the Monthly tab (filters + exclusions),
     * in arrival order (first check-in, earliest first), everyone without a check-in below.
     * Which day: the exported month is the current month -> today; a past month -> its last day; a future month -> its
     * first day. Red = unpaid leave (no check-in), same rule as the Monthly tab; today is "Not checked in yet".
     */
    private function daily(array $filters, Carbon $month, Collection $employees, string $printed, array $described, ?Carbon $day = null): array
    {
        $date = $day?->copy()->startOfDay() ?? match (true) { // $day: the day the dashboard table shows ("This table: Excel")
            $month->isSameMonth(today()) => today(),
            $month->lt(today()) => $month->copy()->endOfMonth()->startOfDay(),
            default => $month->copy()->startOfMonth()->startOfDay(),
        };
        $ids = $employees->pluck('user_id')->flip();
        $rows = DashboardService::arrivalOrder($this->dashboard->rows($date, $date, $filters)->filter(fn ($r) => $ids->has($r['user_id'])));
        $absent = fn ($r) => in_array($r['status'], ['absent', 'not_checked_in'], true) && $date->lt(today()) && ! $date->isWeekend()
            && $date->toDateString() >= (string) $r['since'];
        $status = fn ($r) => match (true) {
            $absent($r) => UnpaidLeave::LABEL,
            $r['status'] === 'not_checked_in' && $date->gte(today()) => 'Not yet',
            in_array($r['status'], ['absent', 'not_checked_in'], true) => 'No check-in (not counted)', // before "Counts from
            $r['status'] === 'off' && $date->isWeekend() => 'Weekend',
            $r['status'] === 'off' => 'Day off',
            in_array($r['status'], ['on_leave', 'authorized_absence'], true) => 'On leave',
            default => ucfirst(str_replace('_', ' ', $r['status'])),
        };

        return [
            'title' => 'Daily attendance '.$date->format('D d M Y'),
            'printed' => $printed,
            'generated_at' => now()->toDateTimeString(),
            'filters' => ['Date' => $date->format('d M Y').' (arrival order: earliest check-in first)'] + $described,
            'columns' => ['No.', 'Name', 'First check-in', 'Check-out', 'Late', 'Status'],
            'rows' => $rows->values()->map(fn ($r, $i) => [
                $i + 1, $r['name'], $r['check_in'] ?? '', $r['check_out'] ?? '',
                $r['check_in'] === null ? '' : ($r['late_minutes'] !== null ? 'yes, '.$r['late_minutes'].' min' : 'no'),
                $status($r),
            ]),
            'totals' => ['Employees' => $rows->count()] + $rows->countBy($status)->sortKeys()->all(),
            'absent' => $rows->values()->filter($absent)->keys()->all(),
            'roster' => $this->roster($date, $rows, $absent, $printed, $described),
        ];
    }

    /**
     * The "Leave roster" tab: for the same day as the Daily tab, who is on approved leave (type, from, to, working
     * days), on a public holiday, unpaid leave (no check-in, red; same rule as the other tabs) or, today, "Not yet".
     * Grouped in that order, names A-Z (case ignored), numbered after sorting.
     */
    private function roster(Carbon $date, Collection $rows, \Closure $absent, string $printed, array $described): array
    {
        $leaves = \App\Models\Leave::whereIn('user_id', $rows->pluck('user_id'))->where('status', 'approved')
            ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->get()->keyBy('user_id');
        $holidays = \App\Models\Holiday::with('department')->whereDate('date', $date)->get();
        $holiday = fn ($r) => $holidays->first(fn ($h) => ! $h->department_id || $h->department?->name === $r['department_name'])?->name;
        $types = \App\Models\LeaveType::labels();
        $order = ['L' => 1, 'H' => 2, UnpaidLeave::SHORT => 3, 'Not yet' => 4];
        $list = $rows->map(function ($r) use ($date, $leaves, $holiday, $types, $absent) {
            $leave = $leaves->get($r['user_id']);

            return match (true) {
                in_array($r['status'], ['on_leave', 'authorized_absence'], true) => [$r['name'], 'L',
                    $leave ? 'On leave' : 'Authorised absence', $leave ? ($types[$leave->type] ?? ucfirst($leave->type)) : '',
                    $leave?->start_date->format('d M Y') ?? '', $leave?->end_date->format('d M Y') ?? '', $leave?->days ?? ''],
                $r['status'] === 'holiday' => [$r['name'], 'H', 'Public holiday'.(($n = $holiday($r)) ? ': '.$n : ''), '', '', '', ''],
                $absent($r) => [$r['name'], UnpaidLeave::SHORT, UnpaidLeave::LABEL, '', '', '', ''],
                $r['status'] === 'not_checked_in' && $date->isToday() => [$r['name'], 'Not yet', 'No check-in so far today (decided after the day)', '', '', '', ''],
                default => null,
            };
        })->filter()->sortBy([fn ($a, $b) => $order[$a[1]] <=> $order[$b[1]], fn ($a, $b) => strcasecmp($a[0], $b[0])])->values();

        return [
            'title' => 'Leave roster '.$date->format('D d M Y'),
            'printed' => $printed,
            'generated_at' => now()->toDateTimeString(),
            'filters' => ['Date' => $date->format('d M Y').' (same day as the Daily tab)'] + $described,
            'columns' => ['No.', 'Name', 'Code', 'Status', 'Leave type', 'From', 'To', 'Working days'],
            'rows' => $list->map(fn ($row, $i) => array_merge([$i + 1], $row)),
            'totals' => [
                'On leave' => $list->where(1, 'L')->count(),
                'Public holiday' => $list->where(1, 'H')->count(),
                UnpaidLeave::LABEL => $list->where(1, UnpaidLeave::SHORT)->count(),
                'Not yet (today)' => $list->where(1, 'Not yet')->count(),
            ],
        ];
    }

    /** BGOC-attendance-December-2026-09-Dec-2026: the month exported, then the export day in Malaysia time. */
    public static function fileName(Carbon $month): string
    {
        return 'BGOC-attendance-'.$month->format('F-Y').'-'.now('Asia/Kuala_Lumpur')->format('d-M-Y');
    }

    /** Human-readable filters for print / export headers. */
    public function describe(array $f, bool $details): array
    {
        $label = fn (?string $v) => $v === null ? '' : str_replace('_', ' ', $v);

        return array_filter([
            'Department' => ($f['department_id'] ?? null) ? Department::find($f['department_id'])?->name : null,
            'Search' => $f['q'] ?? null,
            'Status' => $label($f['status'] ?? null),
            'Verification' => $details ? $label($f['verification'] ?? null) : null,
            'Needs review only' => ! empty($f['needs_review']) ? 'yes' : null,
        ]);
    }

    public static function rawFilters(array $filters, Carbon $month): array
    {
        return array_filter(collect($filters)->except(['from', 'to', 'sort', 'dir'])->all() + ['month' => $month->format('Y-m')]);
    }
}
