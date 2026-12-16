<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\AttendanceFilterRequest;
use App\Models\Department;
use App\Services\AttendanceExcelService;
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
    public function export(AttendanceFilterRequest $request, DashboardService $dashboard, ExportService $exports, AttendanceExcelService $excel)
    {
        $filters = $request->filters();
        $format = $request->validate(['format' => ['required', 'in:xlsx,csv,pdf']])['format'];
        [$from, $to] = $dashboard->range($filters);
        $details = $request->user()->can('view-verification-details'); // Management: no GPS / face / liveness results
        if ($format === 'xlsx') {
            // Excel = the same three-tab file as the 09:10 email (Daily, Monthly, Leave roster) for the month of the
            // table's first day; Daily / Leave roster show that day. CSV / PDF stay the plain table.
            return $exports->downloadReport($request->user(), $excel->month($filters, $from->copy()->startOfMonth(), $details, true, $from), 'xlsx');
        }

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

    /** The month grid as a spreadsheet (AttendanceExcelService, shared with the 09:10 email). One row per employee. */
    public function exportMonth(AttendanceFilterRequest $request, ExportService $exports, AttendanceExcelService $excel)
    {
        $format = $request->validate(['format' => ['required', 'in:xlsx,csv']])['format'];

        return $exports->downloadReport($request->user(),
            $excel->month($request->filters(), $request->month(), $request->user()->can('view-verification-details'), $format === 'xlsx'), $format);
    }

    private function fileName(Carbon $month): string
    {
        return AttendanceExcelService::fileName($month);
    }

    private function describe(array $f, bool $details): array
    {
        return app(AttendanceExcelService::class)->describe($f, $details);
    }

    private function rawFilters(array $filters, Carbon $month): array
    {
        return AttendanceExcelService::rawFilters($filters, $month);
    }

    private function label(?string $v): string
    {
        return $v === null ? '' : str_replace('_', ' ', $v);
    }
}
