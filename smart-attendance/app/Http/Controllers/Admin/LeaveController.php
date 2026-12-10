<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\User;
use App\Services\LeaveService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LeaveController extends Controller
{
    public function index(Request $request)
    {
        $this->allow($request);

        $f = $request->validate([
            'status' => ['nullable', Rule::in(Leave::STATUSES)],
            'user_id' => ['nullable', 'integer'],
            'month' => ['nullable', 'date_format:Y-m'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $month = ! empty($f['month']) ? \Illuminate\Support\Carbon::createFromFormat('!Y-m', $f['month']) : null;

        $leaves = Leave::with(['user', 'approver'])
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            // Leave that touches the month (starts before its end and ends after its start).
            ->when($month, fn ($q) => $q->whereDate('start_date', '<=', $month->copy()->endOfMonth())->whereDate('end_date', '>=', $month))
            ->when($f['q'] ?? null, fn ($q, $term) => $q->whereHas('user', fn ($u) => $u
                ->where('name', 'like', "%{$term}%")->orWhere('employee_id', 'like', "%{$term}%")))
            ->orderByRaw("case when status = 'pending' then 0 else 1 end") // waiting ones first
            ->latest('start_date')
            ->paginate(25)
            ->withQueryString();

        return view('admin.leaves', [
            'leaves' => $leaves,
            'pending' => Leave::where('status', 'pending')->count(),
            'employees' => User::active()->orderBy('name')->get(['id', 'name', 'employee_id']),
            'actions' => LeaveService::TRANSITIONS,
            'typeChoices' => LeaveType::choices(),
            'typeLabels' => LeaveType::labels(),
            'leaveTypes' => LeaveType::orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, LeaveService $service)
    {
        $this->allow($request);

        $data = $request->validate([
            'user_id' => ['required', Rule::exists('users', 'id')->whereNull('archived_at')], // no leave for archived employees
            'type' => ['required', Rule::in(array_keys(LeaveType::choices()))],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'status' => ['required', Rule::in(['pending', 'approved'])],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $service->create($data, $request->user());

        return back()->with('status', 'Leave recorded.');
    }

    public function transition(Request $request, Leave $leave, string $action, LeaveService $service)
    {
        $this->allow($request);
        abort_unless(array_key_exists($action, LeaveService::TRANSITIONS), 404);

        // Approve: reason optional. Reject / cancel: a reason is required (it goes to the employee and the audit log).
        $request->validate(['reason' => [$action === 'approve' ? 'nullable' : 'required', 'string', 'max:500']],
            ['reason.required' => 'Please give a reason to '.$action.' this leave.']);
        $service->transition($leave, $action, $request->input('reason'), $request->user());

        return back()->with('status', 'Leave updated.');
    }

    public function storeType(Request $request, LeaveService $service)
    {
        $this->allow($request);

        $data = $request->validate([
            'key' => ['required', 'string', 'max:20', 'regex:/^[a-z0-9_]+$/'],
            'name' => ['required', 'string', 'max:60'],
        ]);
        $service->addType($data['key'], $data['name']);

        return back()->with('status', 'Leave type saved.');
    }

    public function toggleType(Request $request, LeaveType $type, LeaveService $service)
    {
        $this->allow($request);
        $service->toggleType($type);

        return back()->with('status', 'Leave type updated.');
    }

    protected function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-employees'), 403);
    }
}
