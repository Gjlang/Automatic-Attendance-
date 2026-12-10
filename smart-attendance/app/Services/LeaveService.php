<?php

namespace App\Services;

use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\User;
use App\Notifications\LeaveUpdate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LeaveService
{
    /** Proof files live on the private disk (storage/app/private), served only by LeaveProofController. */
    public const PROOF_DISK = 'local';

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

    /**
     * Approve / reject / cancel. Approve and reject happen once: the status is changed only if it is still pending
     * (one conditional UPDATE, so two people clicking at the same time cannot both decide). Nobody decides their own
     * request. Approve / reject email the employee.
     */
    public function transition(Leave $leave, string $action, ?string $reason, User $actor): void
    {
        [$from, $to] = self::TRANSITIONS[$action];
        $decision = in_array($to, ['approved', 'rejected'], true);

        if ($decision && (int) $leave->user_id === (int) $actor->id) {
            throw ValidationException::withMessages(['reason' => 'You cannot approve or reject your own leave request.']);
        }

        $old = $leave->status;
        $changed = Leave::whereKey($leave->id)->whereIn('status', $from)->update(array_filter([
            'status' => $to,
            'approved_by' => $decision ? $actor->id : null,
            'decided_at' => $decision ? now() : null,
            'decision_reason' => $decision ? $reason : null,
            'updated_at' => now(),
        ], fn ($v) => $v !== null));
        if ($changed === 0) {
            $now = $leave->fresh()?->status ?? $old;
            throw ValidationException::withMessages(['reason' => "This leave is already {$now}; it cannot be {$to}."]);
        }
        $leave->refresh();

        ActivityLogger::audit("leave.{$to}", $leave, ['status' => $old], ['status' => $to], $reason);
        if ($decision && $leave->user?->isActive()) {
            $this->safely(fn () => $leave->user->notify(new LeaveUpdate('decided', $leave)));
        }
    }

    /**
     * An employee asks for their own leave with proof files (validated by the controller: type by content, size,
     * count). HR decides on the Leave records screen; HR, Super Admins and the configured addresses are emailed.
     *
     * @param  list<UploadedFile>  $proofs
     */
    public function request(User $employee, array $data, array $proofs = []): Leave
    {
        $overlaps = Leave::where('user_id', $employee->id)
            ->whereIn('status', ['pending', 'approved'])
            ->whereDate('start_date', '<=', $data['end_date'])
            ->whereDate('end_date', '>=', $data['start_date'])
            ->exists();

        if ($overlaps) {
            throw ValidationException::withMessages(['start_date' => 'You already have leave requested or approved on these dates.']);
        }

        $stored = [];
        try {
            $leave = DB::transaction(function () use ($employee, $data, $proofs, &$stored) {
                $leave = $this->create([
                    'user_id' => $employee->id,
                    'type' => $data['type'],
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'status' => 'pending',
                    'note' => $data['note'] ?? null,
                ], $employee);
                foreach ($proofs as $file) {
                    $ext = $file->guessExtension() === 'pdf' ? 'pdf' : ($file->guessExtension() === 'png' ? 'png' : 'jpg'); // from content
                    $path = $file->storeAs('leave-proofs/'.$leave->id, Str::random(40).'.'.$ext, self::PROOF_DISK);
                    if (! $path) {
                        throw ValidationException::withMessages(['proofs' => 'A file could not be saved. Please try again.']);
                    }
                    $stored[] = ['path' => $path, 'name' => Str::limit(basename($file->getClientOriginalName()), 100, ''),
                        'mime' => $file->getMimeType(), 'size' => $file->getSize()];
                }
                $leave->update(['attachments' => $stored ?: null]);

                return $leave;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $f) { // the row was rolled back: do not keep orphan files
                Storage::disk(self::PROOF_DISK)->delete($f['path']);
            }
            throw $e;
        }

        foreach ($this->approverMailTo($leave) as $to) {
            $this->safely(fn () => $to->notify(new LeaveUpdate('submitted', $leave)));
        }

        return $leave;
    }

    /**
     * Who is told about a new request, one entry per lower-case address: active (not archived) Super Admins and HR
     * Admins except the requester, then attendance.leave.notify_emails, and for emergency leave also
     * attendance.leave.emergency_notify_emails (plain addresses; no account needed, they get the email only).
     *
     * @return array<string, User|\Illuminate\Notifications\AnonymousNotifiable>
     */
    public function approverMailTo(Leave $leave): array
    {
        $to = [];
        foreach (User::role(['Super Admin', 'HR Admin'])->active()->where('id', '!=', $leave->user_id)->get() as $user) {
            $to[Str::lower($user->email)] = $user;
        }
        $extra = array_merge(LoanService::emailList(config('attendance.leave.notify_emails')),
            $leave->type === 'emergency' ? LoanService::emailList(config('attendance.leave.emergency_notify_emails')) : []);
        foreach ($extra as $email) {
            if (! isset($to[$email]) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $to[$email] = Notification::route('mail', $email);
            }
        }

        return $to;
    }

    /** An email problem never undoes a saved request or decision. */
    private function safely(callable $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            report($e);
        }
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
