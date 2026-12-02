<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\EmployeeImportService;
use Illuminate\Http\Request;

/** CSV import: upload -> preview (nothing saved) -> confirm. */
class EmployeeImportController extends Controller
{
    public function create(Request $request)
    {
        $this->allow($request);

        return view('admin.employees.import', ['columns' => EmployeeImportService::COLUMNS]);
    }

    public function preview(Request $request, EmployeeImportService $service)
    {
        $this->allow($request);
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:1024']]);

        $result = $service->preview($request->file('file')->getRealPath(), $request->user());
        if ($result['header_error']) {
            return back()->withErrors(['file' => $result['header_error']]);
        }

        session(['employee_import' => $result['rows']]);

        return view('admin.employees.import-preview', [
            'rows' => $result['rows'],
            'validCount' => count(array_filter($result['rows'], fn ($r) => ! $r['errors'])),
        ]);
    }

    public function store(Request $request, EmployeeImportService $service)
    {
        $this->allow($request);

        $rows = session()->pull('employee_import');
        if (! $rows) {
            return redirect()->route('admin.employees.import')->withErrors(['file' => 'Nothing to import. Upload the file again.']);
        }

        $result = $service->import($rows, $request->user());

        return redirect()->route('admin.employees.index')
            ->with('status', "Imported {$result['created']} employees, skipped {$result['skipped']} rows with errors.");
    }

    protected function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-employees'), 403);
    }
}
