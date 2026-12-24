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

        // R27: decided leave that ended over a month ago moves to "Past leave forms" (one box per employee).
        $isPast = fn ($q) => $q->where('status', '!=', 'pending')->whereDate('end_date', '<', today()->subMonth());
        if ($request->boolean('past')) {
            // shortcut: loads every past form at once; paginate per employee if it grows to thousands of rows.
            return view('admin.leaves-past', [
                'groups' => $this->filtered($request)->where($isPast)->latest('start_date')->get()->groupBy('user_id'),
                'typeLabels' => LeaveType::labels(),
            ]);
        }

        $leaves = $this->filtered($request)
            ->when(! $request->filled('month') && ! $request->filled('user_id'), fn ($q) => $q->whereNot($isPast)) // a chosen month / employee still shows old leave
            ->orderByRaw("case when status = 'pending' then 0 else 1 end") // waiting ones first
            ->latest('start_date')
            ->paginate(25)
            ->withQueryString();

        return view('admin.leaves', [
            'leaves' => $leaves,
            'pending' => Leave::where('status', 'pending')->count(),
            'employees' => User::active()->orderBy('name')->get(['id', 'name', 'employee_id']),
            // Filter list: everyone with a leave record, including people who have since left.
            'people' => User::whereIn('id', Leave::select('user_id'))->orderBy('name')->get(['id', 'name', 'employee_id']),
            'actions' => LeaveService::TRANSITIONS,
            'typeChoices' => LeaveType::choices(),
            'typeLabels' => LeaveType::labels(),
        ]);
    }

    /** Settings > Leave types: add a type or switch one off. */
    public function types(Request $request)
    {
        $this->allow($request);

        return view('admin.leave-types', [
            'tab' => 'types',
            'typeChoices' => LeaveType::choices(),
            'leaveTypes' => LeaveType::orderBy('name')->get(),
        ]);
    }

    /** The list's filters as a CSV (same rows, all pages). */
    public function export(Request $request)
    {
        $this->allow($request);
        $rows = $this->filtered($request)->with('keyHolder')->latest('start_date')->get();
        $labels = LeaveType::labels();
        \App\Services\ActivityLogger::access('leaves', null, 'exported');
        // A cell starting with = + - @ would run as a formula in Excel: prefix it.
        $cell = fn ($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'".$v : (string) $v;

        return response()->streamDownload(function () use ($rows, $labels, $cell) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Employee ID', 'Name', 'Company', 'Type', 'From', 'To', 'Working days', 'Status', 'Reason', 'Key holder', 'Decided by', 'Decided at', 'Decision note']);
            foreach ($rows as $l) {
                fputcsv($out, array_map($cell, [$l->user?->employee_id, $l->user?->name, $l->company, $labels[$l->type] ?? $l->type,
                    $l->start_date->toDateString(), $l->end_date->toDateString(), $l->days, $l->status, $l->note, $l->keyHolder?->name,
                    $l->approver?->name, $l->decided_at?->toDateTimeString(), $l->decision_reason]));
            }
            fclose($out);
        }, 'leave-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    /** Who is off each day of a month: approved and pending leave (pending shown lighter). */
    public function calendar(Request $request)
    {
        $this->allow($request);
        $f = $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = \Illuminate\Support\Carbon::createFromFormat('!Y-m', $f['month'] ?? now()->format('Y-m'));
        $end = $month->copy()->endOfMonth();
        $leaves = Leave::with('user')->whereIn('status', ['approved', 'pending'])
            ->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $month)->orderBy('start_date')->get();

        $holidays = \App\Models\Holiday::whereBetween('date', [$month->toDateString(), $end->toDateString().' 23:59:59'])->get();
        // Leave covers working days only: same rule as LeaveService::workingDays (schedule of the leave's first day).
        $schedules = $leaves->mapWithKeys(fn ($l) => [$l->id => $l->user->schedule($l->start_date)]);
        $works = fn ($l, $d) => ($schedules[$l->id] ? $schedules[$l->id]->isWorkingDay($d) : $d->isWeekday())
            && ! $holidays->contains(fn ($h) => $h->date->isSameDay($d) && ($h->department_id === null || (int) $h->department_id === (int) $l->user->department_id));

        $days = [];
        for ($d = $month->copy(); $d->lte($end); $d->addDay()) {
            $days[$d->toDateString()] = $leaves->filter(fn ($l) => $l->start_date->lte($d) && $l->end_date->gte($d) && $works($l, $d))->values();
        }

        return view('admin.leave-calendar', [
            'month' => $month,
            'days' => $days,
            'typeLabels' => LeaveType::labels(),
            'holidays' => $holidays->keyBy(fn ($h) => $h->date->toDateString()),
        ]);
    }

    private function filtered(Request $request): \Illuminate\Database\Eloquent\Builder
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(Leave::STATUSES)],
            'type' => ['nullable', 'string', 'max:50'],
            'user_id' => ['nullable', 'integer'],
            'month' => ['nullable', 'date_format:Y-m'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $month = ! empty($f['month']) ? \Illuminate\Support\Carbon::createFromFormat('!Y-m', $f['month']) : null;

        return Leave::with(['user.department', 'approver'])
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($f['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            // Leave that touches the month (starts before its end and ends after its start).
            ->when($month, fn ($q) => $q->whereDate('start_date', '<=', $month->copy()->endOfMonth())->whereDate('end_date', '>=', $month))
            ->when($f['q'] ?? null, fn ($q, $term) => $q->whereHas('user', fn ($u) => $u
                ->where('name', 'like', "%{$term}%")->orWhere('employee_id', 'like', "%{$term}%")));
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
        abort_unless(array_key_exists($action, LeaveService::TRANSITIONS), 404);
        $approvals = app(\App\Services\LeaveApprovalService::class);
        // In the email flow, Approve / Not approved signs the waiting step (HOD, then Management), as the email does;
        // that step's addresses may do it too, not only HR.
        $inFlow = $action !== 'cancel' && $approvals->canSignInApp($leave, $request->user());
        if (! $inFlow) {
            $this->allow($request);
        }

        // Approve: reason optional. Reject / cancel: a reason is required (it goes to the employee and the audit log).
        $request->validate([
            'reason' => [$action === 'approve' ? 'nullable' : 'required', 'string', 'max:500'],
            // The approver's drawn signature (required by the service for signed forms); checked again when saved.
            'signature' => ['nullable', 'string', 'starts_with:data:image/png;base64', 'max:'.(int) (LeaveService::SIGNATURE_MAX_BYTES * 1.4)],
        ], ['reason.required' => 'Please give a reason to '.$action.' this leave.']);
        if ($inFlow) {
            return back()->with('status', $approvals->decideInApp($leave, $request->user(), $action, $request->input('signature'), $request->input('reason'), $request->boolean('direct')));
        }
        $service->transition($leave, $action, $request->input('reason'), $request->user(), $request->input('signature'));
        $told = $action === 'cancel' || $leave->user?->isActive();

        return back()->with('status', 'Leave updated.'.($told ? '' : ' The employee is inactive, so no email was sent.'));
    }

    /** Super Admin: delete one leave for good (reason required, audited). */
    public function destroy(Request $request, Leave $leave, LeaveService $service)
    {
        abort_unless($request->user()->hasRole('Super Admin'), 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']], ['reason.required' => 'Please give a reason to delete this leave.']);
        $service->destroy($leave, $request->user(), $data['reason']);

        return redirect()->route('admin.leaves.index')->with('status', 'Leave deleted. It is gone from Leave records and the leave roster.');
    }

    /** Super Admin: delete the ticked leave records for good (one reason for all, each audited). */
    public function destroyMany(Request $request, LeaveService $service)
    {
        abort_unless($request->user()->hasRole('Super Admin'), 403);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], ['ids.required' => 'Tick the leave records to delete first.', 'reason.required' => 'Please give a reason to delete.']);
        $leaves = Leave::whereIn('id', $data['ids'])->get();
        foreach ($leaves as $leave) {
            $service->destroy($leave, $request->user(), $data['reason']);
        }

        return back()->with('status', $leaves->count().' leave record(s) deleted. They are gone from Leave records and the leave roster.');
    }

    /** HR: send the HOD / MANAGEMENT APPROVAL email again (new links) for the step that is waiting. Reason required. */
    public function resendApproval(Request $request, Leave $leave, \App\Services\LeaveApprovalService $approvals)
    {
        $this->allow($request);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']], ['reason.required' => 'Please give a reason to resend the email.']);
        $sent = $approvals->resend($leave, $request->user(), $data['reason']);

        return back()->with('status', "Approval email sent again to {$sent} address(es). Older links in earlier emails no longer work.");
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
