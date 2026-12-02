<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Holiday;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;

class HolidayController extends Controller
{
    public function index(Request $request)
    {
        $this->allow($request);

        $year = (int) $request->query('year', now()->year);

        return view('admin.holidays', [
            'holidays' => Holiday::with('department')->whereYear('date', $year)->orderBy('date')->get(),
            'departments' => Department::orderBy('name')->get(),
            'year' => $year,
        ]);
    }

    public function store(Request $request)
    {
        $this->allow($request);

        $holiday = Holiday::create($this->validated($request) + ['created_by' => $request->user()->id]);

        ActivityLogger::audit('holiday.created', $holiday, null, $this->snapshot($holiday));

        return back()->with('status', 'Holiday added.');
    }

    public function update(Request $request, Holiday $holiday)
    {
        $this->allow($request);

        $data = $this->validated($request, $holiday);
        $old = $this->snapshot($holiday);
        $holiday->update($data);

        ActivityLogger::audit('holiday.updated', $holiday, $old, $this->snapshot($holiday), $request->input('reason'));

        return back()->with('status', 'Holiday updated.');
    }

    public function destroy(Request $request, Holiday $holiday)
    {
        $this->allow($request);
        $request->validate(['reason' => ['required', 'string', 'max:500']]);

        ActivityLogger::audit('holiday.deleted', $holiday, $this->snapshot($holiday), null, $request->input('reason'));
        $holiday->delete();

        return back()->with('status', 'Holiday removed.');
    }

    protected function validated(Request $request, ?Holiday $holiday = null): array
    {
        // whereDate, not Rule::unique: the date cast stores "Y-m-d 00:00:00" on SQLite.
        $duplicate = fn (string $attr, mixed $value, \Closure $fail) => Holiday::whereDate('date', $value)
            ->when($request->filled('department_id'),
                fn ($q) => $q->where('department_id', $request->input('department_id')),
                fn ($q) => $q->whereNull('department_id'))
            ->when($holiday, fn ($q) => $q->whereKeyNot($holiday->id))
            ->exists() && $fail('There is already a holiday on this date for this department.');

        $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        return $request->validate([
            'date' => ['required', 'date_format:Y-m-d', $duplicate],
            'name' => ['required', 'string', 'max:255'],
            'department_id' => ['nullable', 'exists:departments,id'],
        ]);
    }

    protected function snapshot(Holiday $holiday): array
    {
        return ['date' => $holiday->date->toDateString(), 'name' => $holiday->name, 'department_id' => $holiday->department_id];
    }

    protected function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-employees'), 403);
    }
}
