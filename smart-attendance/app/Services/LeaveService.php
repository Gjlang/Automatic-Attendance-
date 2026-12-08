<?php

namespace App\Services;

use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class LeaveService
{
    /** Allowed status changes: action => [from statuses, to status]. */
    public const TRANSITIONS = [
        'approve' => [['pending'], 'approved'],
        'reject' => [['pending'], 'rejected'],
        'cancel' => [['pending', 'approved'], 'cancelled'],
    ];

    public function create(array $data, User $actor): Leave
    {
        $leave = Leave::create($data + [
            'approved_by' => ($data['status'] ?? 'pending') === 'approved' ? $actor->id : null,
        ]);

        ActivityLogger::audit('leave.created', $leave, null, $leave->only(['user_id', 'type', 'start_date', 'end_date', 'status']));

        return $leave;
    }

    public function transition(Leave $leave, string $action, string $reason, User $actor): void
    {
        [$from, $to] = self::TRANSITIONS[$action];

        if (! in_array($leave->status, $from, true)) {
            throw ValidationException::withMessages(['reason' => "A {$leave->status} leave cannot be {$to}."]);
        }

        $old = $leave->status;
        $leave->update([
            'status' => $to,
            'approved_by' => in_array($to, ['approved', 'rejected'], true) ? $actor->id : $leave->approved_by,
        ]);

        ActivityLogger::audit("leave.{$to}", $leave, ['status' => $old], ['status' => $to], $reason);
    }

    /** An employee asks for their own leave; HR decides on the existing Leave records screen. */
    public function request(User $employee, array $data): Leave
    {
        $overlaps = Leave::where('user_id', $employee->id)
            ->whereIn('status', ['pending', 'approved'])
            ->whereDate('start_date', '<=', $data['end_date'])
            ->whereDate('end_date', '>=', $data['start_date'])
            ->exists();

        if ($overlaps) {
            throw ValidationException::withMessages(['start_date' => 'You already have leave requested or approved on these dates.']);
        }

        return $this->create([
            'user_id' => $employee->id,
            'type' => $data['type'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'status' => 'pending',
            'note' => $data['note'] ?? null,
        ], $employee);
    }

    /** Employees may withdraw only their own, still pending, requests. */
    public function cancelOwn(Leave $leave, User $employee): void
    {
        if ((int) $leave->user_id !== (int) $employee->id || $leave->status !== 'pending') {
            throw ValidationException::withMessages(['reason' => 'Only your own pending requests can be cancelled.']);
        }

        $this->transition($leave, 'cancel', 'Withdrawn by the employee', $employee);
    }

    public function addType(string $key, string $name): LeaveType
    {
        if (! LeaveType::exists()) {
            // First custom type: copy the built-ins in so they stay selectable (HR may switch them off).
            foreach (LeaveType::builtIn() as $k => $label) {
                LeaveType::create(['key' => $k, 'name' => $label]);
            }
        }

        $type = LeaveType::updateOrCreate(['key' => $key], ['name' => $name, 'active' => true]);
        ActivityLogger::audit('leave_type.saved', $type, null, $type->only(['key', 'name', 'active']));

        return $type;
    }

    public function toggleType(LeaveType $type): void
    {
        if ($type->active && LeaveType::where('active', true)->count() === 1) {
            throw ValidationException::withMessages(['name' => 'At least one leave type must stay active.']);
        }

        $type->update(['active' => ! $type->active]);
        ActivityLogger::audit('leave_type.'.($type->active ? 'activated' : 'deactivated'), $type, null, ['active' => $type->active]);
    }
}
