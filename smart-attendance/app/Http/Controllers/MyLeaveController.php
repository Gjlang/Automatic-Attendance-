<?php

namespace App\Http\Controllers;

use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Services\LeaveService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Employees request and withdraw their own leave. Off unless HR enables leave_requests_enabled. */
class MyLeaveController extends Controller
{
    public function index(Request $request)
    {
        $this->allow($request);

        return view('leaves.mine', [
            'leaves' => Leave::where('user_id', $request->user()->id)->latest('start_date')->paginate(20),
            'typeChoices' => LeaveType::choices(),
            'typeLabels' => LeaveType::labels(),
        ]);
    }

    public function store(Request $request, LeaveService $service)
    {
        $this->allow($request);

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(LeaveType::choices()))],
            // Sick leave is often asked for afterwards; same look-back as corrections.
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.today()->subDays((int) config('attendance.corrections.max_days_back'))->toDateString()],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date', 'before_or_equal:'.today()->addYear()->toDateString()],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $service->request($request->user(), $data);

        return redirect()->route('leaves.mine')->with('status', 'Leave requested. HR will decide.');
    }

    public function cancel(Request $request, Leave $leave, LeaveService $service)
    {
        $this->allow($request);
        abort_unless((int) $leave->user_id === (int) $request->user()->id, 404);

        $service->cancelOwn($leave, $request->user());

        return redirect()->route('leaves.mine')->with('status', 'Request withdrawn.');
    }

    private function allow(Request $request): void
    {
        abort_unless(Setting::get('leave_requests_enabled'), 404);
        abort_unless($request->user()->can('use-attendance'), 403);
    }
}
