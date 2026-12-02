<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Export;
use App\Services\ActivityLogger;
use App\Services\ExportService;
use App\Services\Logs\LogRegistry;
use Illuminate\Http\Request;

/** Logs section. Read-only: there are no update or delete routes for any log. */
class LogController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->can('export-logs'), 403);

        return view('admin.logs.index', [
            'types' => collect(LogRegistry::accessibleTypes($request->user()))->mapWithKeys(fn ($t) => [$t => LogRegistry::get($t)['label']]),
        ]);
    }

    public function show(Request $request, string $type)
    {
        abort_unless(in_array($type, LogRegistry::keys(), true), 404);
        abort_unless(LogRegistry::canAccess($request->user(), $type), 403);
        $filters = $this->filters($request);

        ActivityLogger::access('log', null, 'viewed:'.$type);

        return view('admin.logs.show', [
            'type' => $type,
            'def' => LogRegistry::get($type),
            'rows' => LogRegistry::query($type, $filters)->paginate(50)->withQueryString(),
            'filters' => $filters,
            'departments' => Department::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Per-log export (current filters) or "export all logs" (types[] = every allowed type). */
    public function export(Request $request, ExportService $exports)
    {
        abort_unless($request->user()->can('export-logs'), 403);
        $data = $request->validate([
            'types' => ['required', 'array', 'min:1'],
            'types.*' => ['string'],
            'format' => ['required', 'in:xlsx,csv,pdf'],
        ]);

        $exports->requestLogs($request->user(), $data['types'], $this->filters($request), $data['format']);

        return redirect()->route('admin.exports.index')->with('status', 'Export started. It shows "Ready" here when the file can be downloaded.');
    }

    public function exports(Request $request)
    {
        abort_unless($request->user()->can('export-logs') || $request->user()->can('view-reports'), 403);

        return view('admin.logs.exports', [
            'exports' => Export::where('requested_by', $request->user()->id)->latest()->limit(30)->get(),
        ]);
    }

    public function download(Request $request, Export $export, ExportService $exports)
    {
        return $exports->download($export, $request->user());
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'user_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:40'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
    }
}
