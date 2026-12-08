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

        $leaves = Leave::with(['user', 'approver'])
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('q'), fn ($q, $term) => $q->whereHas('user', fn ($u) => $u
                ->where('name', 'like', "%{$term}%")->orWhere('employee_id', 'like', "%{$term}%")))
            ->latest('start_date')
            ->paginate(25)
            ->withQueryString();

        return view('admin.leaves', [
            'leaves' => $leaves,
            'employees' => User::where('status', 'active')->orderBy('name')->get(['id', 'name', 'employee_id']),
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
            'user_id' => ['required', 'exists:users,id'],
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

        $request->validate(['reason' => ['required', 'string', 'max:500']]);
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
