<?php

namespace App\Services;

use App\Models\Leave;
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
}
