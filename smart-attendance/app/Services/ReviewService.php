<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * HR review queue: records that are rejected, pending or flagged (new device, GPS flags...).
 * Every decision needs a comment, keeps the original status (original_status + audit log) and is logged.
 */
class ReviewService
{
    public const PRESENT_STATUSES = ['present_on_time', 'present_late', 'checked_out', 'early_departure'];

    public function queue(array $f = []): LengthAwarePaginator
    {
        return $this->waiting()->with(['user.department', 'day', 'attempt.faceVerifications', 'attempt.kiosk'])
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['date'] ?? null, fn ($q, $d) => $q->whereDate('server_time', $d))
            ->when($f['department_id'] ?? null, fn ($q, $d) => $q->whereHas('user', fn ($u) => $u->where('department_id', $d)))
            ->when($f['q'] ?? null, fn ($q, $s) => $q->whereHas('user', fn ($u) => $u->where(fn ($w) => $w
                ->where('name', 'like', '%'.addcslashes($s, '%_\\').'%')->orWhere('employee_id', $s))))
            ->oldest('server_time')
            ->paginate(25)
            ->withQueryString();
    }

    /** Records waiting for an HR decision (the badge on the dashboard and the navigation). Counted once per request. */
    public function waitingCount(): int
    {
        $attrs = request()->attributes;
        if (! $attrs->has('review_waiting_count')) {
            $attrs->set('review_waiting_count', $this->waiting()->count());
        }

        return $attrs->get('review_waiting_count');
    }

    private function waiting(): \Illuminate\Database\Eloquent\Builder
    {
        return AttendanceRecord::where('needs_review', true)->whereNull('reviewed_at')->whereNull('superseded_at');
    }

    public function approve(AttendanceRecord $record, string $comment, User $actor): void
    {
        $this->decide($record, $comment, $actor, 'approved', function (AttendanceRecord $record) {
            $status = in_array($record->status, self::PRESENT_STATUSES, true) ? $record->status : $this->validStatus($record);
            $record->status = $status;
            $this->applyToDay($record);
        });
    }

    public function reject(AttendanceRecord $record, string $comment, User $actor): void
    {
        $this->decide($record, $comment, $actor, 'rejected', function (AttendanceRecord $record) {
            $record->status = 'rejected';
            $day = $record->day;
            // A confirmed-invalid check-in with no other valid one: the day counts as absent.
            if ($record->type === 'in' && $day->check_in_record_id === $record->id) {
                $day->update(['day_status' => 'absent', 'status' => $day->status === 'open' ? 'closed' : $day->status]);
            }
        });
    }

    /** The employee is asked to scan again; the record itself is left as it is. */
    public function retake(AttendanceRecord $record, string $comment, User $actor): void
    {
        $this->decide($record, $comment, $actor, 'retake', fn () => null);
    }

    private function decide(AttendanceRecord $record, string $comment, User $actor, string $decision, callable $change): void
    {
        if ($record->reviewed_at || ! $record->needs_review || $record->superseded_at) {
            throw ValidationException::withMessages(['comment' => 'This record was already reviewed.']);
        }
        $actor->refuseOwn($record->user_id, 'comment', 'review a scan');

        DB::transaction(function () use ($record, $comment, $actor, $decision, $change) {
            $old = $record->only(['status', 'needs_review', 'review_reason']);
            $record->original_status ??= $record->status;
            $change($record);
            $record->fill([
                'needs_review' => false,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'review_decision' => $decision,
                'review_comment' => $comment,
            ])->save();

            ActivityLogger::audit("attendance.review_{$decision}", $record, $old,
                $record->only(['status', 'original_status', 'needs_review', 'review_decision']), $comment);
        });
    }

    /** What the record would have been if verification had passed (judged at its own server time). */
    private function validStatus(AttendanceRecord $record): string
    {
        $day = $record->day;
        if ($record->type === 'out') {
            return $day->expected_end_at && $record->server_time->lt($day->expected_end_at) ? 'early_departure' : 'checked_out';
        }

        $schedule = $record->user->schedule($day->work_date);
        $late = $schedule && $record->server_time->gt($schedule->shiftOn($day->work_date)['start']->addMinutes((int) $schedule->grace_minutes));

        return $late ? 'present_late' : 'present_on_time';
    }

    private function applyToDay(AttendanceRecord $record): void
    {
        $day = $record->day;

        if ($record->type === 'in') {
            $day->fill([
                'check_in_record_id' => $record->id,
                'opened_at' => $record->server_time,
                'day_status' => $record->status === 'present_late' ? 'late' : 'present',
            ]);
            if ($day->status === 'unverified') {
                $day->status = $day->check_out_record_id ? 'closed' : 'open';
            }
            $day->save();

            return;
        }

        // Approved check-out that had not closed the day (it was rejected): close it at the record's own time.
        if ($day->check_out_record_id !== $record->id) {
            $this->closeAt($day, $record);
        }
    }

    private function closeAt(AttendanceDay $day, AttendanceRecord $record): void
    {
        if ($day->check_out_record_id) {
            AttendanceRecord::whereKey($day->check_out_record_id)->update(['superseded_at' => now()]);
        }
        $breaks = (int) $day->break_minutes;
        $day->update([
            'check_out_record_id' => $record->id,
            'closed_at' => $record->server_time,
            'total_minutes' => $day->opened_at ? max(0, (int) abs($day->opened_at->diffInMinutes($record->server_time)) - $breaks) : null,
            'status' => 'closed',
        ]);
    }
}
