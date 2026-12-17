<?php

namespace App\Services;

use App\Models\Holiday;
use App\Models\Leave;
use App\Models\LeaveApprovalToken;
use App\Models\LeaveType;
use App\Models\User;
use App\Notifications\LeaveUpdate;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LeaveService
{
    /** Proof files live on the private disk (storage/app/private), served only by LeaveProofController. */
    public const PROOF_DISK = 'local';

    /** A drawn signature is a small PNG; anything bigger is not a signature. */
    public const SIGNATURE_MAX_BYTES = 200_000;

    /** Allowed status changes: action => [from statuses, to status]. */
    public const TRANSITIONS = [
        'approve' => [['pending'], 'approved'],
        'reject' => [['pending'], 'rejected'],
        'cancel' => [['pending', 'approved'], 'cancelled'],
    ];

    public function create(array $data, User $actor): Leave
    {
        // HR recording leave for someone (Leave records screen). An employee's own request comes through request().
        if (($data['status'] ?? 'pending') === 'approved') {
            $actor->refuseOwn($data['user_id'], 'user_id', 'record approved leave');
        }
        $data['days'] ??= $this->workingDays(User::findOrFail($data['user_id']), $data['start_date'], $data['end_date']);
        $leave = Leave::create($data + [
            'approved_by' => ($data['status'] ?? 'pending') === 'approved' ? $actor->id : null,
        ]);

        ActivityLogger::audit('leave.created', $leave, null, $leave->only(['user_id', 'type', 'start_date', 'end_date', 'status']));
        if ($leave->status === 'approved') {
            $this->syncDays($leave, true);
        }

        return $leave;
    }

    /**
     * Approve / reject / cancel. Approve and reject happen once: the status is changed only if it is still pending
     * (one conditional UPDATE, so two people clicking at the same time cannot both decide). Nobody decides their own
     * request. Approve / reject email the employee.
     */
    public function transition(Leave $leave, string $action, ?string $reason, User $actor, ?string $signature = null): void
    {
        [$from, $to] = self::TRANSITIONS[$action];
        $decision = in_array($to, ['approved', 'rejected'], true);

        if ($decision || $leave->status === 'approved') { // own pending leave: "Withdraw" on My leave
            $actor->refuseOwn($leave->user_id, 'reason', $decision ? 'approve or reject leave' : 'cancel approved leave');
        }
        // A signed form gets the approver's signature too (the paper's "HOD's Approval" box). Leave HR recorded
        // itself, and requests made before signatures existed, can be decided without one.
        if ($decision && $leave->applicant_signature && ! $signature) {
            throw ValidationException::withMessages(['signature' => 'Please sign to '.($to === 'approved' ? 'approve' : 'reject').' this leave form.']);
        }
        $signed = $decision && $signature ? $this->storeSignature($leave, 'approver', $signature) : null;

        $old = $leave->status;
        $changed = Leave::whereKey($leave->id)->whereIn('status', $from)->update(array_filter([
            'status' => $to,
            'approved_by' => $decision ? $actor->id : null,
            'decided_at' => $decision ? now() : null,
            'decision_reason' => $decision ? $reason : null,
            'approver_signature' => $signed,
            'updated_at' => now(),
        ], fn ($v) => $v !== null));
        if ($changed === 0) {
            if ($signed) {
                Storage::disk(self::PROOF_DISK)->delete($signed); // someone else decided first: drop this signature
            }
            $now = $leave->fresh()?->status ?? $old;
            throw ValidationException::withMessages(['reason' => "This leave is already {$now}; it cannot be {$to}."]);
        }
        $leave->refresh();
        // Decided or cancelled in the app: every open HOD / Management link stops working (no reminders either).
        LeaveApprovalToken::where(['leave_id' => $leave->id, 'state' => 'open'])->update(['state' => 'closed', 'updated_at' => now()]);
        $synced = $to === 'approved' || ($to === 'cancelled' && $old === 'approved') ? $this->syncDays($leave, $to === 'approved') : 0;

        ActivityLogger::audit("leave.{$to}", $leave, ['status' => $old], ['status' => $to] + ($synced ? ['attendance_days_updated' => $synced] : []), $reason);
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
        if ($this->workingDays($employee, $data['start_date'], $data['end_date']) === 0) {
            throw ValidationException::withMessages(['start_date' => 'These dates have no working days (weekend or public holiday).']);
        }
        // Annual leave only for people with an entitlement that year (HR can still record leave for anyone).
        $year = (int) substr($data['start_date'], 0, 4);
        if ($data['type'] === 'annual' && ! app(LeaveBoardService::class)->entitlement($employee, $year)['eligible']) {
            throw ValidationException::withMessages(['type' => "Annual leave is not part of your entitlement for {$year}. Please choose another leave type or talk to HR."]);
        }

        $stored = [];
        try {
            $leave = DB::transaction(function () use ($employee, $data, $proofs, &$stored) {
                // Checked inside the transaction (user row locked): a double tap cannot create the same leave twice.
                User::whereKey($employee->id)->lockForUpdate()->first();
                $overlaps = Leave::where('user_id', $employee->id)
                    ->whereIn('status', ['pending', 'approved'])
                    ->whereDate('start_date', '<=', $data['end_date'])
                    ->whereDate('end_date', '>=', $data['start_date'])
                    ->exists();
                if ($overlaps) {
                    throw ValidationException::withMessages(['start_date' => 'You already have leave requested or approved on these dates.']);
                }

                $leave = $this->create([
                    'user_id' => $employee->id,
                    'type' => $data['type'],
                    'start_date' => $data['start_date'],
                    'end_date' => $data['end_date'],
                    'status' => 'pending',
                    'note' => $data['note'] ?? null,
                    'company' => $data['company'] ?? null,
                    'key_holder_id' => $data['key_holder_id'] ?? null,
                ], $employee);
                if (! empty($data['signature'])) {
                    $path = $this->storeSignature($leave, 'applicant', $data['signature']);
                    $stored[] = ['path' => $path, 'signature' => true];
                    $leave->applicant_signature = $path;
                }
                foreach ($proofs as $file) {
                    $stored[] = $this->storeProof($leave, $file);
                }
                $files = array_values(array_filter($stored, fn ($f) => empty($f['signature'])));
                $leave->update(['attachments' => $files ?: null, 'applicant_signature' => $leave->applicant_signature]);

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
        // R15: "HOD APPROVAL" email with the no-login Review and sign link (off when no HOD / Management address is set).
        $this->safely(fn () => app(LeaveApprovalService::class)->start($leave));

        return $leave;
    }

    /**
     * The employee adds documents to their own pending or approved leave (e.g. the MC after sick leave was sent).
     * At most Leave::MAX_PROOFS files in all; the leave row is locked so two uploads at once cannot pass that limit.
     *
     * @param  list<UploadedFile>  $proofs
     */
    public function addProofs(Leave $leave, User $employee, array $proofs): void
    {
        if ((int) $leave->user_id !== (int) $employee->id) {
            throw ValidationException::withMessages(['proofs' => 'You can only add documents to your own leave.']);
        }

        $stored = [];
        try {
            DB::transaction(function () use ($leave, $proofs, &$stored) {
                $fresh = Leave::whereKey($leave->id)->lockForUpdate()->firstOrFail();
                if (! in_array($fresh->status, ['pending', 'approved'], true)) {
                    throw ValidationException::withMessages(['proofs' => "This leave is {$fresh->status}: documents can no longer be added."]);
                }
                $files = $fresh->attachments ?? [];
                if (count($files) + count($proofs) > Leave::MAX_PROOFS) {
                    throw ValidationException::withMessages(['proofs' => 'At most '.Leave::MAX_PROOFS.' files per leave ('.count($files).' already attached).']);
                }
                foreach ($proofs as $file) {
                    $stored[] = $this->storeProof($fresh, $file);
                }
                $fresh->update(['attachments' => array_merge($files, $stored)]);
                ActivityLogger::audit('leave.proof_added', $fresh, ['files' => count($files)], ['files' => count($files) + count($stored)]);
            });
        } catch (\Throwable $e) {
            foreach ($stored as $f) { // rolled back: do not keep orphan files
                Storage::disk(self::PROOF_DISK)->delete($f['path']);
            }
            throw $e;
        }

        // Same people as a new request (HR, Super Admins, configured addresses), so the MC is seen without checking.
        foreach ($this->approverMailTo($leave) as $to) {
            $this->safely(fn () => $to->notify(new LeaveUpdate('proof_added', $leave)));
        }
    }

    /** One proof file onto the private disk; the extension comes from the content, not the name. */
    private function storeProof(Leave $leave, UploadedFile $file): array
    {
        $ext = $file->guessExtension() === 'pdf' ? 'pdf' : ($file->guessExtension() === 'png' ? 'png' : 'jpg');
        $path = $file->storeAs('leave-proofs/'.$leave->id, Str::random(40).'.'.$ext, self::PROOF_DISK);
        if (! $path) {
            throw ValidationException::withMessages(['proofs' => 'A file could not be saved. Please try again.']);
        }

        return ['path' => $path, 'name' => Str::limit(basename($file->getClientOriginalName()), 100, ''),
            'mime' => $file->getMimeType(), 'size' => $file->getSize()];
    }

    /**
     * Stored working days of every leave covering these dates, counted again (a holiday was added, moved or removed),
     * so "Annual leave taken" and the balance never count a public holiday.
     *
     * @param  list<\DateTimeInterface>  $dates
     */
    public function recountDays(array $dates): void
    {
        foreach ($dates as $date) {
            $leaves = Leave::with('user')->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->get();
            foreach ($leaves as $leave) {
                $days = $leave->user ? $this->workingDays($leave->user, $leave->start_date, $leave->end_date) : $leave->days;
                if ($days !== $leave->days) {
                    $leave->update(['days' => $days]);
                }
            }
        }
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

    /**
     * Days applied for: the employee's working days in the range, minus public / company holidays.
     * shortcut: uses the schedule in force on the first day for the whole range; split the leave if a schedule changes mid-leave.
     */
    public function workingDays(User $user, mixed $start, mixed $end): int
    {
        $start = Carbon::parse($start)->startOfDay();
        $end = Carbon::parse($end)->startOfDay();
        $schedule = $user->schedule($start);
        $holidays = Holiday::whereBetween('date', [$start->toDateString(), $end->toDateString().' 23:59:59'])
            ->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', $user->department_id))
            ->get()->map(fn ($h) => $h->date->toDateString())->all();

        $days = 0;
        for ($d = $start->copy(); $d->lte($end); $d->addDay()) {
            $working = $schedule ? $schedule->isWorkingDay($d) : $d->isWeekday();
            $days += ($working && ! in_array($d->toDateString(), $holidays, true)) ? 1 : 0;
        }

        return $days;
    }

    /**
     * The form's right-hand boxes for one calendar year: annual leave entitlement, taken, balance, and medical leave taken.
     * Approved leave only, counted in the year it starts. Entitlement is null until HR sets it on the employee.
     *
     * @return array{year: int, entitlement: ?int, taken: int, balance: ?int, medical: int}
     */
    public function balance(User $user, ?int $year = null): array
    {
        // R14: the leave board's figures (entitlement per year, carry-forward, working days split by date).
        $year ??= (int) now()->year;
        $b = app(LeaveBoardService::class)->forUser($user, $year);

        return ['year' => $year, 'eligible' => $b['eligible'], 'entitlement' => $b['eligible'] ? $b['entitled'] : null,
            'carried' => $b['carried_valid'], 'taken' => $b['alt'], 'balance' => $b['balance'], 'medical' => $b['mct']];
    }

    /**
     * Keeps stored attendance days in step with a leave decision. Approved: days the nightly close marked "absent"
     * (no check-in) become "on_leave". Approved leave cancelled: those "on_leave" days (no check-in, over, not covered
     * by other approved leave) go back to "absent". Locked pay periods are never changed. Returns the days changed.
     */
    public function syncDays(Leave $leave, bool $approved): int
    {
        $days = \App\Models\AttendanceDay::where('user_id', $leave->user_id)
            ->whereBetween('work_date', [$leave->start_date->toDateString(), $leave->end_date->toDateString().' 23:59:59'])
            ->whereNull('check_in_record_id')->where('day_status', $approved ? 'absent' : 'on_leave')->get();
        $changed = 0;
        foreach ($days as $day) {
            $date = $day->work_date->toDateString();
            $covered = ! $approved && Leave::where('user_id', $leave->user_id)->where('status', 'approved')->whereKeyNot($leave->id)
                ->whereDate('start_date', '<=', $date)->whereDate('end_date', '>=', $date)->exists();
            if (\App\Support\UnpaidLeave::isLocked($date) || $covered || (! $approved && $date >= today()->toDateString())) {
                continue;
            }
            $day->update(['day_status' => $approved ? 'on_leave' : 'absent']);
            $changed++;
        }

        return $changed;
    }

    /** Saves a drawn signature (PNG data URL from the signature pad) on the private disk and returns its path. */
    public function storeSignature(Leave $leave, string $who, string $dataUrl): string
    {
        $png = preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m) ? base64_decode($m[1], true) : false;
        $info = $png ? @getimagesizefromstring($png) : false;
        if (! $info || $info['mime'] !== 'image/png' || strlen($png) > self::SIGNATURE_MAX_BYTES || $info[0] > 2000 || $info[1] > 1000) {
            throw ValidationException::withMessages(['signature' => 'The signature could not be read. Please sign again.']);
        }
        $path = "leave-signatures/{$leave->id}/{$who}-".Str::random(20).'.png';
        if (! Storage::disk(self::PROOF_DISK)->put($path, $png)) {
            throw ValidationException::withMessages(['signature' => 'The signature could not be saved. Please try again.']);
        }

        return $path;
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

    /**
     * Super Admin: removes a leave from the system for good (records, roster, Excel, balances). Approved days on the
     * attendance sheet are freed first (as cancel does); its email links, proof files and signatures go too. The audit
     * log keeps who / whose / type / dates / status and the reason.
     */
    public function destroy(Leave $leave, User $actor, string $reason): void
    {
        $leave->loadMissing('user');
        $summary = ['employee' => $leave->user?->name, 'user_id' => $leave->user_id, 'type' => $leave->type,
            'start_date' => $leave->start_date->toDateString(), 'end_date' => $leave->end_date->toDateString(),
            'status' => $leave->status, 'days' => $leave->days, 'files' => count($leave->attachments ?? [])];
        $paths = array_filter([...array_column($leave->attachments ?? [], 'path'),
            $leave->applicant_signature, $leave->approver_signature, $leave->hod_signature, $leave->mgmt_signature]);

        DB::transaction(function () use ($leave, $actor, $reason, $summary) {
            if ($leave->status === 'approved') {
                $this->syncDays($leave, false);
            }
            LeaveApprovalToken::where('leave_id', $leave->id)->delete();
            ActivityLogger::audit('leave.deleted', $leave, $summary, ['deleted_by' => $actor->name], $reason);
            $leave->delete();
        });
        $disk = Storage::disk(self::PROOF_DISK);
        $disk->delete(array_values($paths));
        $disk->deleteDirectory('leave-proofs/'.$leave->id);
        $disk->deleteDirectory('leave-signatures/'.$leave->id);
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
