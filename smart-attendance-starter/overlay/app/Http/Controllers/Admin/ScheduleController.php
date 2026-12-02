<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\WorkSchedule;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;

class ScheduleController extends Controller
{
    public function index(Request $request)
    {
        $this->allow($request);

        return view('admin.schedules', ['schedules' => WorkSchedule::orderBy('name')->get()]);
    }

    public function store(Request $request)
    {
        $this->allow($request);

        $schedule = WorkSchedule::create($this->validated($request));
        $this->ensureSingleDefault($schedule);

        ActivityLogger::audit('schedule.created', $schedule, null, $schedule->toArray());

        return back()->with('status', 'Schedule added.');
    }

    public function update(Request $request, WorkSchedule $schedule)
    {
        $this->allow($request);

        $old = $schedule->only(['name', 'start_time', 'end_time', 'grace_minutes', 'working_days', 'is_default']);
        $schedule->update($this->validated($request));
        $this->ensureSingleDefault($schedule);

        ActivityLogger::audit('schedule.updated', $schedule, $old, $schedule->only(array_keys($old)), $request->input('reason'));

        return back()->with('status', 'Schedule updated.');
    }

    protected function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'grace_minutes' => ['required', 'integer', 'min:0', 'max:180'],
            'working_days' => ['nullable', 'array'],
            'working_days.*' => ['integer', 'between:1,7'],
            'is_default' => ['nullable', 'boolean'],
        ]);

        $data['is_default'] = $request->boolean('is_default');
        $data['working_days'] = array_map('intval', $data['working_days'] ?? [1, 2, 3, 4, 5]);

        return $data;
    }

    protected function ensureSingleDefault(WorkSchedule $schedule): void
    {
        if ($schedule->is_default) {
            WorkSchedule::where('id', '!=', $schedule->id)->update(['is_default' => false]);
        }
    }

    protected function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-employees'), 403);
    }
}
