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
    public function month(array $filters, Carbon $month, bool $details, bool $xlsx = true): array
    {
        $grid = $this->dashboard->month($filters, $month, $this->reports, forExport: true);
        $dates = collect($grid['dates'])->map->toDateString();
        $workdays = collect($grid['dates'])->reject->isWeekend()->map->toDateString()->flip();
        $today = today()->toDateString();
        $printed = now('Asia/Kuala_Lumpur')->format('d M Y');
        $described = $this->describe($filters, $details);

        return [
            'type' => 'attendance_month',
            'sheet' => $xlsx ? AttendanceWorkbook::class : null, // tabs Monthly + Daily, coloured; CSV = Monthly, plain
            'daily' => $xlsx ? $this->daily($filters, $month, $grid['employees'], $printed, $described) : null,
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
                $dates->flatMap(fn ($d) => [$e['cells'][$d]['in'] ?? ($e['cells'][$d]['mark'] ?? ''), $e['cells'][$d]['out'] ?? ''])->all(),
                [$e['summary']['attended'], $e['summary']['late'], $e['summary']['absent'], $e['summary']['leave']])),
            'totals' => $grid['totals'],
            'user_ids' => $grid['employees']->pluck('user_id')->all(), // the 09:10 email lists exactly these people
            // Red cells (Excel only): per row, the indexes of unpaid days (no check-in). A working day (not a weekend,
            // holiday or approved leave, schedule says working) with no check-in, from the start date, up to the
            // archive date (no cell after it), and over (before today) or marked absent by close-day. See UnpaidLeave.
            'absent' => $grid['employees']->map(fn ($e) => $dates->keys()->filter(function ($k) use ($e, $dates, $workdays, $today) {
                $d = $dates[$k];
                $status = $e['cells'][$d]['status'] ?? null;

                return $workdays->has($d) && $d >= (string) $e['since']
                    && ($status === 'absent' || ($status === 'not_checked_in' && $d < $today));
            })->values()->all())->all(),
        ];
    }

    /**
     * The "Daily" tab: one day of the exported month, the same employees as the Monthly tab (filters + exclusions),
     * in arrival order (first check-in, earliest first), everyone without a check-in below.
     * Which day: the exported month is the current month -> today; a past month -> its last day; a future month -> its
     * first day. Red = unpaid leave (no check-in), same rule as the Monthly tab; today is "Not checked in yet".
     */
    private function daily(array $filters, Carbon $month, Collection $employees, string $printed, array $described): array
    {
        $date = match (true) {
            $month->isSameMonth(today()) => today(),
            $month->lt(today()) => $month->copy()->endOfMonth()->startOfDay(),
            default => $month->copy()->startOfMonth()->startOfDay(),
        };
        $ids = $employees->pluck('user_id')->flip();
        $rows = DashboardService::arrivalOrder($this->dashboard->rows($date, $date, $filters)->filter(fn ($r) => $ids->has($r['user_id'])));
        $absent = fn ($r) => $r['status'] === 'absent' || ($r['status'] === 'not_checked_in' && $date->lt(today()) && ! $date->isWeekend()
            && $date->toDateString() >= (string) $r['since']);
        $status = fn ($r) => match (true) {
            $absent($r) => UnpaidLeave::LABEL,
            $r['status'] === 'not_checked_in' => 'Not checked in yet',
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
