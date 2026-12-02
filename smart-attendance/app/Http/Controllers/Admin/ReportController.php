<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\User;
use App\Services\ExportService;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function index(Request $request, ReportService $reports)
    {
        abort_unless($request->user()->can('view-reports'), 403);
        [$type, $filters] = $this->input($request);

        return view('admin.reports.index', [
            'type' => $type,
            'report' => $reports->run($type, $filters, $request->user()->can('view-verification-details')),
            'departments' => Department::orderBy('name')->get(['id', 'name']),
            'employees' => User::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Small reports download straight away; large ones are queued (see Admin > Exports). */
    public function export(Request $request, ReportService $reports, ExportService $exports)
    {
        abort_unless($request->user()->can('view-reports'), 403);
        [$type, $filters] = $this->input($request);
        $format = $request->validate(['format' => ['required', 'in:xlsx,csv,pdf']])['format'];

        $report = $reports->run($type, $filters, $request->user()->can('view-verification-details'));
        $rows = $report['rows']->count();

        if ($format === 'pdf' && $rows > config('attendance.exports.pdf_max_rows')) {
            return back()->withErrors(['format' => 'Too many rows for PDF. Use Excel.']);
        }
        if ($rows > config('attendance.exports.sync_max_rows')) {
            $exports->requestReport($request->user(), $type, $report['raw_filters'], $format);

            return redirect()->route('admin.exports.index')->with('status', 'Large report: it is being prepared. It will appear here when ready.');
        }

        return $exports->downloadReport($request->user(), $report, $format);
    }

    private function input(Request $request): array
    {
        $data = $request->validate([
            'type' => ['nullable', Rule::in(array_keys(ReportService::TYPES))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'department_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:40'],
        ]);

        return [$data['type'] ?? 'daily', collect($data)->except('type')->all()];
    }
}
