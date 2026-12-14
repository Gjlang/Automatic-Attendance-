<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Services\DashboardService;
use App\Services\ExportService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AttendanceDashboardController extends Controller
{
    public function index(Request $request, DashboardService $dashboard)
    {
        abort_unless($request->user()->can('view-all-attendance'), 403);
        $filters = $this->filters($request);
        [$from, $to] = $dashboard->range($filters);

        return view('admin.attendance.index', [
            'filters' => $filters,
            'from' => $from,
            'to' => $to,
            'overview' => $dashboard->overview(),
            'rows' => $dashboard->table($filters),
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

    /** Exactly what the table shows (same filters and sort), every row, not one page. Logged like every export. */
    public function export(Request $request, DashboardService $dashboard, ExportService $exports)
    {
        abort_unless($request->user()->can('view-all-attendance'), 403);
        $filters = $this->filters($request);
        $format = $request->validate(['format' => ['required', 'in:xlsx,csv,pdf']])['format'];
        [$from, $to] = $dashboard->range($filters);
        $details = $request->user()->can('view-verification-details'); // Management: no GPS / face / liveness results

        $rows = $dashboard->table($filters, 100000)->getCollection();
        if ($format === 'pdf' && $rows->count() > config('attendance.exports.pdf_max_rows')) {
            return back()->withErrors(['format' => 'Too many rows for PDF. Use Excel, or pick fewer days.']);
        }

        $hm = fn ($m) => $m === null ? '' : intdiv((int) $m, 60).'h '.((int) $m % 60).'m';
        $pair = fn (array $results) => collect($results)->map(fn ($r) => $r ?? '-')->join(' / ');
        $label = fn (?string $v) => $v === null ? '' : str_replace('_', ' ', $v);
        $department = ($filters['department_id'] ?? null) ? Department::find($filters['department_id'])?->name : null;

        return $exports->downloadReport($request->user(), [
            'type' => 'attendance_dashboard',
            'title' => 'Attendance '.$from->toDateString().($from->ne($to) ? ' to '.$to->toDateString() : ''),
            'generated_at' => now()->toDateTimeString(),
            'raw_filters' => array_filter($filters + ['from' => $from->toDateString(), 'to' => $to->toDateString()]),
            'filters' => array_filter([
                'Dates' => $from->toDateString().' to '.$to->toDateString(),
                'Search' => $filters['q'] ?? null,
                'Department' => $department,
                'Status' => $label($filters['status'] ?? null),
                'Verification' => $details ? $label($filters['verification'] ?? null) : null,
                'Needs review only' => ! empty($filters['needs_review']) ? 'yes' : null,
            ]),
            'columns' => array_merge(['Employee', 'Employee ID', 'Department', 'Date', 'In', 'Out', 'Hours', 'Status', 'Needs review'],
                $details ? ['Location (in / out)', 'Face (in / out)', 'Liveness (in / out)'] : []),
            'rows' => $rows->map(fn ($r) => array_merge([
                $r['name'], $r['employee_id'], $r['department_name'], $r['date'], $r['check_in'] ?? '', $r['check_out'] ?? '',
                $hm($r['total_minutes']), $label($r['status']), $r['needs_review'] ? 'yes' : '',
            ], $details ? [$pair($r['location']), $pair($r['face']), $pair($r['liveness'])] : [])),
            'totals' => ['Rows' => $rows->count()] + $rows->countBy(fn ($r) => $label($r['status']))->sortKeys()->all(),
        ], $format);
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'department_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', Rule::in([...array_keys(DashboardService::STATUS_GROUPS), 'checked_out', 'off'])],
            'verification' => ['nullable', Rule::in(DashboardService::VERIFICATION_FILTERS)],
            'needs_review' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(DashboardService::SORTS)],
            'dir' => ['nullable', 'in:asc,desc'],
        ]);
    }
}
