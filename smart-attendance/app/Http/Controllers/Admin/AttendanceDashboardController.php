<?php

namespace App\Http\Controllers\Admin;

use App\Exports\AttendanceWorkbook;
use App\Http\Controllers\Controller;
use App\Http\Requests\AttendanceFilterRequest;
use App\Models\Department;
use App\Services\DashboardService;
use App\Services\ExportService;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/** Page, print and exports all take AttendanceFilterRequest (which also checks view-all-attendance). */
class AttendanceDashboardController extends Controller
{
    public function index(AttendanceFilterRequest $request, DashboardService $dashboard, ReportService $reports)
    {
        $filters = $request->filters();
        [$from, $to] = $dashboard->range($filters);
        $layout = $from->eq($to) ? 'list' : $request->layout();
        $query = array_filter($filters, fn ($v) => $v !== null && $v !== '');

        // Several days: one row per employee with a column per day (like the month Excel), 25 employees a page.
        $grid = null;
        if ($layout === 'grid') {
            $grid = $dashboard->grid($filters, $from, $to, $reports);
            $page = LengthAwarePaginator::resolveCurrentPage();
            $grid['employees'] = new LengthAwarePaginator($grid['employees']->forPage($page, 25)->values(), $grid['employees']->count(), 25, $page,
                ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => $query]);
        }

        return view('admin.attendance.index', [
            'layout' => $layout,
            'grid' => $grid,
            'filters' => $filters,
            'from' => $from,
            'to' => $to,
            'month' => $request->filled('month') ? $request->month() : $from->copy()->startOfMonth(),
            'presets' => DashboardService::presets(),
            // Non-date filters, carried into Print month / Month Excel so they use exactly the filters on screen.
            'keep' => array_filter(collect($filters)->except(['from', 'to', 'sort', 'dir'])->all(), fn ($v) => $v !== null && $v !== ''),
            'overview' => $dashboard->overview(),
            'rows' => $grid ? null : $dashboard->table($filters)->appends($from->eq($to) ? [] : ['view' => 'list']),
            'departments' => Department::orderBy('name')->get(['id', 'name']),
            'rateChart' => $dashboard->attendanceRateByDay(),
            'lateChart' => $dashboard->lateByDepartment(),
            // Raw GPS / face / liveness results only for people allowed to see evidence (not Management).
            'showDetails' => $request->user()->can('view-verification-details'),
        ]);
    }

    /** Small endpoint polled every 60 s by the overview cards. */
    public function overview(Request $request, DashboardService $dashboard)
    {
        abort_unless($request->user()->can('view-all-attendance'), 403);

        return response()->json($dashboard->overview());
    }

    /**
     * Exactly what the table shows (same filters and sort), every row, not one page. Logged like every export.
     * No Status or Working hours columns (on screen only).
     */
    public function export(AttendanceFilterRequest $request, DashboardService $dashboard, ExportService $exports)
    {
        $filters = $request->filters();
        $format = $request->validate(['format' => ['required', 'in:xlsx,csv,pdf']])['format'];
        [$from, $to] = $dashboard->range($filters);
        $details = $request->user()->can('view-verification-details'); // Management: no GPS / face / liveness results

        $rows = $dashboard->exportable($dashboard->table($filters, 100000)->getCollection());
        if ($format === 'pdf' && $rows->count() > config('attendance.exports.pdf_max_rows')) {
            return back()->withErrors(['format' => 'Too many rows for PDF. Use Excel, or pick fewer days.']);
        }

        $pair = fn (array $results) => collect($results)->map(fn ($r) => $r ?? '-')->join(' / ');

        return $exports->downloadReport($request->user(), [
            'type' => 'attendance_dashboard',
            'filename' => $this->fileName($from), // a custom range is named after its start month
            'title' => 'Attendance '.$from->toDateString().($from->ne($to) ? ' to '.$to->toDateString() : ''),
            'generated_at' => now()->toDateTimeString(),
            'raw_filters' => array_filter($filters + ['from' => $from->toDateString(), 'to' => $to->toDateString()]),
            'filters' => ['Dates' => $from->toDateString().' to '.$to->toDateString()] + $this->describe($filters, $details),
            'columns' => array_merge(['Employee', 'Employee ID', 'Department', 'Date', 'In', 'Out', 'Needs review'],
                $details ? ['Location (in / out)', 'Face (in / out)', 'Liveness (in / out)'] : []),
            'rows' => $rows->map(fn ($r) => array_merge([
                $r['name'], $r['employee_id'], $r['department_name'], $r['date'], $r['check_in'] ?? '', $r['check_out'] ?? '',
                $r['needs_review'] ? 'yes' : '',
            ], $details ? [$pair($r['location']), $pair($r['face']), $pair($r['liveness'])] : [])),
            'totals' => ['Rows' => $rows->count()] + $rows->countBy(fn ($r) => $this->label($r['status']))->sortKeys()->all(),
        ], $format);
    }

    /** The whole month on A4 landscape (browser print). Same filters as the page; logged as format "print". */
    public function print(AttendanceFilterRequest $request, DashboardService $dashboard, ReportService $reports, ExportService $exports)
    {
        $filters = $request->filters();
        $month = $request->month();
        $grid = $dashboard->month($filters, $month, $reports);
        $exports->logPrint($request->user(), 'attendance_month', $this->rawFilters($filters, $month), $grid['employees']->count());

        return view('admin.attendance.print', $grid + [
            'month' => $month,
            'filters' => $this->describe($filters, $request->user()->can('view-verification-details')),
            'generatedAt' => now(),
            // Opened in a new tab, so "Back" is a real link to the page with the same filters.
            'backUrl' => route('admin.attendance.index', array_filter(collect($filters)->except(['from', 'to'])->all(), fn ($v) => $v !== null && $v !== '')),
        ]);
    }

    /** The month grid as a spreadsheet: separate In and Out columns per day, then the summary. One row per employee. */
    public function exportMonth(AttendanceFilterRequest $request, DashboardService $dashboard, ReportService $reports, ExportService $exports)
    {
        $filters = $request->filters();
        $format = $request->validate(['format' => ['required', 'in:xlsx,csv']])['format'];
        $month = $request->month();
        $grid = $dashboard->month($filters, $month, $reports, forExport: true);
        $dates = collect($grid['dates'])->map->toDateString();
        $workdays = collect($grid['dates'])->reject->isWeekend()->map->toDateString()->flip();
        $today = today()->toDateString();
        $printed = now('Asia/Kuala_Lumpur')->format('d M Y');
        $described = $this->describe($filters, $request->user()->can('view-verification-details'));

        return $exports->downloadReport($request->user(), [
            'type' => 'attendance_month',
            'sheet' => $format === 'xlsx' ? AttendanceWorkbook::class : null, // tabs Monthly + Daily, coloured; CSV = Monthly, plain
            'daily' => $format === 'xlsx' ? $this->daily($filters, $month, $grid['employees'], $dashboard, $printed, $described) : null,
            'filename' => $this->fileName($month),
            'printed' => $printed,
            'title' => 'Monthly attendance '.$month->format('F Y'),
            'generated_at' => now()->toDateTimeString(),
            'raw_filters' => $this->rawFilters($filters, $month),
            'filters' => ['Month' => $month->format('F Y')] + $described,
            'columns' => array_merge(['No.', 'Employee', 'Employee ID', 'Department'],
                collect($grid['dates'])->flatMap(fn (Carbon $d) => [$d->format('d D').' In', $d->format('d D').' Out'])->all(),
                ['Present', 'Late', 'Absent', 'Leave']),
            'rows' => $grid['employees']->map(fn ($e, $i) => array_merge([$i + 1, $e['name'], $e['employee_id'], $e['department']],
                $dates->flatMap(fn ($d) => [$e['cells'][$d]['in'] ?? ($e['cells'][$d]['mark'] ?? ''), $e['cells'][$d]['out'] ?? ''])->all(),
                [$e['summary']['attended'], $e['summary']['late'], $e['summary']['absent'], $e['summary']['leave']])),
            'totals' => $grid['totals'],
            // Red cells (Excel only): per row, the indexes of absent days. Absent = a working day (not a weekend, holiday
            // or approved leave, schedule says working) with no check-in, after the account was created, up to the archive
            // date (no cell after it), and over (before today) unless close-day already marked it absent.
            'absent' => $grid['employees']->map(fn ($e) => $dates->keys()->filter(function ($k) use ($e, $dates, $workdays, $today) {
                $d = $dates[$k];
                $status = $e['cells'][$d]['status'] ?? null;

                return $workdays->has($d) && $d >= (string) $e['since']
                    && ($status === 'absent' || ($status === 'not_checked_in' && $d < $today));
            })->values()->all())->all(),
        ], $format);
    }

    /**
     * The "Daily" tab: one day of the exported month, the same employees as the Monthly tab (filters + exclusions),
     * in arrival order (first check-in, earliest first), everyone without a check-in below.
     * Which day: the exported month is the current month -> today; a past month -> its last day; a future month -> its
     * first day. Absent (red) = same rule as the Monthly tab: a working day before today, or marked absent by close-day.
     */
    private function daily(array $filters, Carbon $month, $employees, DashboardService $dashboard, string $printed, array $described): array
    {
        $date = match (true) {
            $month->isSameMonth(today()) => today(),
            $month->lt(today()) => $month->copy()->endOfMonth()->startOfDay(),
            default => $month->copy()->startOfMonth()->startOfDay(),
        };
        $ids = $employees->pluck('user_id')->flip();
        $rows = DashboardService::arrivalOrder($dashboard->rows($date, $date, $filters)->filter(fn ($r) => $ids->has($r['user_id'])));
        $absent = fn ($r) => $r['status'] === 'absent' || ($r['status'] === 'not_checked_in' && $date->lt(today()) && ! $date->isWeekend()
            && $date->toDateString() >= (string) $r['since']);
        $status = fn ($r) => match (true) {
            $absent($r) => 'Absent',
            $r['status'] === 'off' && $date->isWeekend() => 'Weekend',
            $r['status'] === 'off' => 'Day off',
            in_array($r['status'], ['on_leave', 'authorized_absence'], true) => 'On leave',
            default => ucfirst($this->label($r['status'])),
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
    private function fileName(Carbon $month): string
    {
        return 'BGOC-attendance-'.$month->format('F-Y').'-'.now('Asia/Kuala_Lumpur')->format('d-M-Y');
    }

    /** Human-readable filters for print / export headers. */
    private function describe(array $f, bool $details): array
    {
        return array_filter([
            'Department' => ($f['department_id'] ?? null) ? Department::find($f['department_id'])?->name : null,
            'Search' => $f['q'] ?? null,
            'Status' => $this->label($f['status'] ?? null),
            'Verification' => $details ? $this->label($f['verification'] ?? null) : null,
            'Needs review only' => ! empty($f['needs_review']) ? 'yes' : null,
        ]);
    }

    private function rawFilters(array $filters, Carbon $month): array
    {
        return array_filter(collect($filters)->except(['from', 'to', 'sort', 'dir'])->all() + ['month' => $month->format('Y-m')]);
    }

    private function label(?string $v): string
    {
        return $v === null ? '' : str_replace('_', ' ', $v);
    }
}
