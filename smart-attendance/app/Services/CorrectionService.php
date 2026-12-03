<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\CorrectionRequest;
use App\Models\User;
use App\Notifications\CorrectionDecided;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manual changes to attendance. Records are never overwritten or deleted: a correction adds new
 * attendance_records rows (source = manual_correction) and marks the old ones superseded, then recalculates the day.
 * Every change is audited with old values, new values and the reason.
 */
class CorrectionService
{
    // ---------- employee requests ----------

    public function submit(User $user, array $data, ?UploadedFile $attachment): CorrectionRequest
    {
        $date = Carbon::parse($data['work_date']);
        if (CorrectionRequest::where('user_id', $user->id)->whereDate('work_date', $date)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['work_date' => 'You already have a pending request for this date.']);
        }

        $request = CorrectionRequest::create([
            'user_id' => $user->id,
            'attendance_record_id' => $this->dayOf($user, $date)?->check_in_record_id,
            'work_date' => $date->toDateString(),
            'requested_change' => array_filter(['check_in' => $data['check_in'] ?? null, 'check_out' => $data['check_out'] ?? null]),
            'reason' => $data['reason'],
            'attachment_path' => $attachment?->store('corrections', config('attendance.face.disk')),
        ]);

        ActivityLogger::audit('correction.requested', $request, null, $request->only(['work_date', 'requested_change']), $data['reason']);

        return $request;
    }

    public function approve(CorrectionRequest $request, string $decisionReason, User $actor): void
    {
        $this->ensurePending($request);

        DB::transaction(function () use ($request, $decisionReason, $actor) {
            $change = $request->requested_change;
            $this->apply($request->user, $request->work_date, $change['check_in'] ?? null, $change['check_out'] ?? null,
                'Correction request #'.$request->id.': '.$decisionReason, $request);
            $this->decide($request, 'approved', $decisionReason, $actor);
        });

        $request->user->notify(new CorrectionDecided($request->fresh()));
    }

    public function reject(CorrectionRequest $request, string $decisionReason, User $actor): void
    {
        $this->ensurePending($request);
        DB::transaction(fn () => $this->decide($request, 'rejected', $decisionReason, $actor));
        $request->user->notify(new CorrectionDecided($request->fresh()));
    }

    private function decide(CorrectionRequest $request, string $status, string $reason, User $actor): void
    {
        $request->update(['status' => $status, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_reason' => $reason]);
        ActivityLogger::audit("correction.{$status}", $request, ['status' => 'pending'], ['status' => $status], $reason);
    }

    private function ensurePending(CorrectionRequest $request): void
    {
        if ($request->status !== 'pending') {
            throw ValidationException::withMessages(['decision_reason' => 'This request was already decided.']);
        }
    }

    // ---------- HR direct correction and authorised absence ----------

    /**
     * Sets check-in and/or check-out of $user on $date (times "H:i", server time zone).
     * A check-out earlier than the check-in is taken as the next day (night shift).
     */
    public function apply(User $user, Carbon $date, ?string $checkIn, ?string $checkOut, string $reason, ?CorrectionRequest $request = null): AttendanceDay
    {
        if (! $checkIn && ! $checkOut) {
            throw ValidationException::withMessages(['check_in' => 'Give a check-in time, a check-out time or both.']);
        }

        return DB::transaction(function () use ($user, $date, $checkIn, $checkOut, $reason, $request) {
            $date = $date->copy()->startOfDay();
            $schedule = $user->schedule($date);
            $shift = $schedule?->shiftOn($date);
            $day = $this->dayOf($user, $date) ?? new AttendanceDay([
                'user_id' => $user->id, 'work_date' => $date, 'status' => 'no_scan', 'expected_end_at' => $shift['end'] ?? null,
            ]);
            $old = $this->snapshot($day);
            $day->expected_end_at ??= $shift['end'] ?? null; // needed to judge early departure
            $day->save();

            if ($checkIn) {
                $at = Carbon::parse($date->toDateString().' '.$checkIn);
                $late = $shift && $at->gt($shift['start']->copy()->addMinutes((int) $schedule->grace_minutes));
                $record = $this->addRecord($user, $day, 'in', $at, $late ? 'present_late' : 'present_on_time', $request);
                $this->supersede($day->check_in_record_id);
                $day->fill([
                    'check_in_record_id' => $record->id,
                    'opened_at' => $at,
                    'day_status' => $late ? 'late' : 'present',
                    'status' => $day->check_out_record_id ? 'closed' : 'open',
                ]);
            }

            if ($checkOut) {
                if (! $day->opened_at) {
                    throw ValidationException::withMessages(['check_out' => 'There is no check-in on this date. Give a check-in time too.']);
                }
                $at = Carbon::parse($date->toDateString().' '.$checkOut);
                if ($at->lte($day->opened_at)) {
                    $at->addDay(); // night shift: check-out after midnight
                }
                $early = $day->expected_end_at && $at->lt($day->expected_end_at);
                $record = $this->addRecord($user, $day, 'out', $at, $early ? 'early_departure' : 'checked_out', $request);
                $this->supersede($day->check_out_record_id);
                $day->fill([
                    'check_out_record_id' => $record->id,
                    'closed_at' => $at,
                    'status' => 'closed',
                    'day_status' => in_array($day->day_status, ['present', 'late'], true) ? $day->day_status : 'present',
                ]);
            }

            if ($day->opened_at && $day->closed_at) {
                $day->total_minutes = max(0, (int) abs($day->opened_at->diffInMinutes($day->closed_at)) - (int) $day->break_minutes);
            }
            $day->save();

            ActivityLogger::audit('attendance.corrected', $day, $old, $this->snapshot($day), $reason);

            return $day;
        });
    }

    public function recordAuthorizedAbsence(User $user, Carbon $date, string $reason, ?string $evidenceNote): AttendanceDay
    {
        $day = $this->dayOf($user, $date);
        if ($day?->opened_at && $day->status !== 'unverified') {
            throw ValidationException::withMessages(['work_date' => 'The employee checked in on this date. Correct the record instead.']);
        }

        return DB::transaction(function () use ($user, $date, $reason, $evidenceNote, $day) {
            $day ??= new AttendanceDay(['user_id' => $user->id, 'work_date' => $date->toDateString(), 'status' => 'no_scan']);
            $old = $this->snapshot($day);
            $day->fill(['day_status' => 'authorized_absence', 'note' => $evidenceNote])->save();
            ActivityLogger::audit('attendance.authorized_absence', $day, $old, $this->snapshot($day) + ['note' => $evidenceNote], $reason);

            return $day;
        });
    }

    /** Day statuses HR may set by hand. pending_review / off are left to the system. */
    public const MANUAL_STATUSES = ['present', 'late', 'absent', 'missing_checkout', 'authorized_absence', 'on_leave', 'holiday'];

    /**
     * Super Admin / HR override: sets the day status directly (scan records are untouched), creating the day
     * when the employee never scanned. Always audited with the reason.
     */
    public function setStatus(User $user, Carbon $date, string $status, string $reason): AttendanceDay
    {
        if (! in_array($status, self::MANUAL_STATUSES, true)) {
            throw ValidationException::withMessages(['status' => 'This status cannot be set by hand.']);
        }

        $day = DB::transaction(function () use ($user, $date, $status, $reason) {
            $day = $this->dayOf($user, $date) ?? new AttendanceDay(['user_id' => $user->id, 'work_date' => $date->toDateString(), 'status' => 'no_scan']);
            $old = $this->snapshot($day);
            $day->fill(['day_status' => $status])->save();
            ActivityLogger::audit('attendance.status_changed', $day, $old, $this->snapshot($day), $reason);

            return $day;
        });
        Cache::forget('dashboard.overview.'.$date->toDateString()); // cards show the change at once

        return $day;
    }

    private function addRecord(User $user, AttendanceDay $day, string $type, Carbon $at, string $status, ?CorrectionRequest $request): AttendanceRecord
    {
        return AttendanceRecord::create([
            'user_id' => $user->id, 'attendance_day_id' => $day->id, 'correction_request_id' => $request?->id,
            'type' => $type, 'server_time' => $at, 'status' => $status, 'source' => 'manual_correction',
            'needs_review' => false, 'reviewed_by' => auth()->id(), 'reviewed_at' => now(),
        ]);
    }

    private function supersede(?int $recordId): void
    {
        if ($recordId) {
            AttendanceRecord::whereKey($recordId)->whereNull('superseded_at')->update(['superseded_at' => now()]);
        }
    }

    private function dayOf(User $user, Carbon $date): ?AttendanceDay
    {
        return AttendanceDay::where('user_id', $user->id)->whereDate('work_date', $date)->latest('id')->first();
    }

    private function snapshot(AttendanceDay $day): array
    {
        return [
            'check_in' => $day->opened_at?->toDateTimeString(),
            'check_out' => $day->closed_at?->toDateTimeString(),
            'day_status' => $day->day_status,
            'total_minutes' => $day->total_minutes,
        ];
    }
}
