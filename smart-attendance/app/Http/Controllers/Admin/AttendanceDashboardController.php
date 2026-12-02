<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Services\DashboardService;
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
