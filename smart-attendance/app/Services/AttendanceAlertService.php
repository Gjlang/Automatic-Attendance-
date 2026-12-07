<?php

namespace App\Services;

use App\Jobs\SendAttendanceAlert;
use App\Models\AttendanceAlert;
use App\Models\AttendanceAttempt;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\AttendanceNeedsReview;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * HR alerts for attempts that end pending or rejected (setting notifications_enabled, default OFF).
 *  - instant: one queued job per attempt; outage-pending attempts wait for the face re-check first;
 *  - daily_digest: attendance:alert-digest sends one message with the day's alerts.
 * At most notifications_max_per_employee_per_day alerts per person and day are sent. Nothing here may break a scan:
 * the caller swallows exceptions, and delivery runs on the queue.
 */
class AttendanceAlertService
{
    private const OUTAGE = ['pending_face_service_unavailable', 'pending_liveness_service_unavailable'];

    public static function needsReview(?string $finalResult): bool
    {
        return $finalResult !== null && (str_starts_with($finalResult, 'pending') || str_starts_with($finalResult, 'rejected'));
    }

    /** Called after a scan is saved. */
    public function attemptFinished(int $attemptId): void
    {
        if (! Setting::get('notifications_enabled')) {
            return;
        }
        $attempt = AttendanceAttempt::find($attemptId);
        if (! $attempt || ! self::needsReview($attempt->final_result)) {
            return;
        }

        $alert = AttendanceAlert::firstOrCreate(['attempt_id' => $attempt->id], [
            'user_id' => $attempt->user_id, 'work_date' => $attempt->server_time->toDateString(), 'status' => $attempt->final_result,
        ]);

        if ($alert->wasRecentlyCreated && Setting::get('notifications_mode') === 'instant') {
            $job = SendAttendanceAlert::dispatch($alert->id);
            if (in_array($attempt->final_result, self::OUTAGE, true)) {
                $job->delay(now()->addMinutes((int) config('attendance.notifications.outage_delay_minutes')));
            }
        }
    }

    /** Instant mode, from SendAttendanceAlert. */
    public function deliver(AttendanceAlert $alert): void
    {
        if ($alert->state !== 'queued' || ! Setting::get('notifications_enabled') || Setting::get('notifications_mode') !== 'instant') {
            return; // switched off or to digest meanwhile: a queued alert is left for the digest
        }
        if (! $this->stillWaiting($alert)) {
            return;
        }
        if ($this->sentToday($alert) >= (int) Setting::get('notifications_max_per_employee_per_day')) {
            $alert->update(['state' => 'throttled']);

            return;
        }

        $this->send(collect([$alert]), false);
    }

    /** Daily digest mode, from attendance:alert-digest. Returns the number of scans listed. */
    public function digest(): int
    {
        if (! Setting::get('notifications_enabled') || Setting::get('notifications_mode') !== 'daily_digest') {
            return 0;
        }

        $max = (int) Setting::get('notifications_max_per_employee_per_day');
        $listed = AttendanceAlert::with(['attempt', 'user'])->where('state', 'queued')->orderBy('id')->get()
            ->filter(fn (AttendanceAlert $a) => $this->stillWaiting($a))
            ->groupBy(fn (AttendanceAlert $a) => $a->user_id.'|'.$a->work_date->toDateString())
            ->flatMap(function (Collection $sameDay) use ($max) {
                $sameDay->slice($max)->each(fn ($a) => $a->update(['state' => 'throttled']));

                return $sameDay->take($max);
            });

        return $listed->isEmpty() ? 0 : $this->send($listed->values(), true);
    }

    /** Active members of the recipient role who may review attendance. */
    public function recipients(): Collection
    {
        // whereHas, not User::role(): a role renamed after the setting was saved means "nobody", not an exception.
        return User::whereHas('roles', fn ($q) => $q->where('name', (string) Setting::get('notifications_recipient_role')))
            ->where('status', 'active')->get()
            ->filter(fn (User $u) => $u->can('review-attendance'))->values();
    }

    /** The only data a message may carry. */
    public function line(AttendanceAlert $alert): array
    {
        return [
            'name' => $alert->user?->name,
            'employee_id' => $alert->user?->employee_id,
            'date' => $alert->work_date->toDateString(),
            'time' => $alert->attempt->server_time->format('H:i'),
            'status' => str_replace('_', ' ', $alert->attempt->final_result),
        ];
    }

    private function send(Collection $alerts, bool $digest): int
    {
        $recipients = $this->recipients();
        if ($recipients->isEmpty()) {
            AttendanceAlert::whereIn('id', $alerts->pluck('id'))->update(['state' => 'no_recipients']);

            return 0;
        }

        Notification::send($recipients, new AttendanceNeedsReview(
            $alerts->map(fn ($a) => $this->line($a))->all(), route('admin.review.index'), $digest));
        AttendanceAlert::whereIn('id', $alerts->pluck('id'))->update(['state' => 'sent', 'notified_at' => now()]);

        return $alerts->count();
    }

    /** False (and marked resolved) when the attempt was fixed meanwhile, e.g. the face re-check verified it. */
    private function stillWaiting(AttendanceAlert $alert): bool
    {
        if (self::needsReview($alert->attempt?->final_result)) {
            return true;
        }
        $alert->update(['state' => 'resolved']);

        return false;
    }

    private function sentToday(AttendanceAlert $alert): int
    {
        return AttendanceAlert::where('user_id', $alert->user_id)->whereDate('work_date', $alert->work_date)
            ->where('state', 'sent')->count();
    }
}
