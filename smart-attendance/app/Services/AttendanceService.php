<?php

namespace App\Services;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\FaceProfile;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\Setting;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Jobs\RetryFaceVerification;
use App\Services\Face\FaceMatchResult;
use App\Services\ImageSanitizer;
use App\Services\Face\FaceServiceUnavailable;
use App\Services\Face\FaceVerifier;
use App\Services\Liveness\LivenessResult;
use App\Services\Liveness\LivenessServiceUnavailable;
use App\Services\Liveness\LivenessVerifier;
use App\Services\Liveness\ReplayGuard;
use App\Services\Location\GpsFlagDetector;
use App\Services\Location\LocationResult;
use App\Services\Location\LocationVerifier;
use App\Support\UnpaidLeave;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Same-day morning/evening flow (spec section 4.3).
 *
 *  - no open day            -> mode "checkin"
 *  - open day               -> mode "checkout" (asks to confirm if scanned within min_work_minutes)
 *  - day already closed     -> mode "done" (check-out time can be updated within the update window)
 *
 * Every scan: LocationVerifier (GPS), then FaceVerifier (Phase 4). Liveness comes in Phase 5.
 * A failed or pending location never creates a present_* status; it creates a record for HR review.
 */
class AttendanceService
{
    private const MAX_FACE_MISMATCHES = 2;

    /** Set during submit() when perf_timing_enabled is on. */
    protected ?PerfTimer $perf = null;

    public function __construct(
        protected LocationVerifier $locationVerifier,
        protected GpsFlagDetector $gpsFlags,
        protected FaceVerifier $faces,
        protected LivenessVerifier $liveness,
        protected ReplayGuard $replayGuard,
    ) {}

    // ---------- nonce (replay protection) ----------

    public function issueNonce(): string
    {
        $value = Str::random(40);
        session(['attendance_nonce' => [
            'value' => $value,
            'expires_at' => now()->addMinutes((int) Setting::get('nonce_ttl_minutes', 2))->timestamp,
            // Active liveness challenge for THIS attempt only. It lives and dies with the nonce, so a burst recorded
            // for one attempt cannot be replayed on another; the client never chooses it.
            'challenge' => $this->pickChallenge(),
        ]]);

        return $value;
    }

    /** none | blink | turn_head (setting liveness_challenge). */
    protected function pickChallenge(): string
    {
        $setting = (string) Setting::get('liveness_challenge');

        return in_array($setting, ['blink', 'turn_head'], true) ? $setting : 'none';
    }

    /** The challenge of the nonce currently in the session (shown on the attendance page). */
    public function currentChallenge(): string
    {
        return (string) (session('attendance_nonce')['challenge'] ?? 'none');
    }

    protected function nonceValid(?string $given): bool
    {
        $stored = session('attendance_nonce');

        return $given
            && is_array($stored)
            && hash_equals((string) $stored['value'], $given)
            && now()->timestamp <= (int) $stored['expires_at'];
    }

    // ---------- state ----------

    public function state(User $user): array
    {
        $this->closeStaleDays($user);

        $open = AttendanceDay::where('user_id', $user->id)
            ->where('status', 'open')
            ->latest('opened_at')
            ->first();

        if ($open) {
            $minutes = abs($open->opened_at->diffInMinutes(now()));
            // R23: no check-out before the end of the working hours (everyone), unless Emergency Leave for that day
            // is approved by HOD and Management. Days without a schedule end have no limit.
            $opensAt = $open->expected_end_at ?? $user->schedule($open->work_date)?->shiftOn($open->work_date)['end'];
            $emergency = Leave::where(['user_id' => $user->id, 'type' => 'emergency'])->whereIn('status', ['pending', 'approved'])
                ->whereDate('start_date', '<=', $open->work_date)->whereDate('end_date', '>=', $open->work_date)
                ->orderByRaw("status = 'approved' desc")->latest('id')->first();
            $early = $opensAt && now()->lt($opensAt);

            return [
                'mode' => 'checkout',
                'day' => $open,
                'needs_confirm' => $minutes < (int) Setting::get('min_work_minutes'),
                'open_break' => $open->breaks()->whereNull('ended_at')->latest('started_at')->first(),
                'breaks_enabled' => (bool) Setting::get('breaks_enabled'),
                'opens_at' => $opensAt,
                'emergency' => $emergency,
                'too_early' => $early && $emergency?->status !== 'approved',
            ];
        }

        $shift = $this->currentShift($user);

        $closedToday = AttendanceDay::where('user_id', $user->id)
            ->whereDate('work_date', $shift['date'])
            ->where('status', 'closed')
            ->latest('closed_at')
            ->first();

        if ($closedToday) {
            $window = (int) Setting::get('checkout_update_window_minutes');
            $canUpdate = $closedToday->closed_at
                && abs($closedToday->closed_at->diffInMinutes(now())) <= $window;

            return ['mode' => 'done', 'day' => $closedToday, 'can_update' => $canUpdate];
        }

        // Scanning late in the shift with no check-in is most likely an evening "check-out" scan.
        // Do not silently create a late check-in: warn and offer a correction request instead.
        $noCheckIn = $shift['start'] && now()->gt($shift['start']->copy()->addSeconds(
            intdiv($shift['end']->getTimestamp() - $shift['start']->getTimestamp(), 2)
        ));

        return ['mode' => 'checkin', 'no_checkin_warning' => $noCheckIn];
    }

    /** Why check-out is not open yet (shown on the scan page and returned by a scan). */
    public static function tooEarlyMessage(array $state): string
    {
        $at = $state['opens_at']->format('H:i');

        return $state['emergency']?->status === 'pending'
            ? "Check-out opens at {$at}. Your Emergency Leave is waiting for approval (HOD, then Management): you can check out as soon as Management approves."
            : "Check-out opens at {$at}. Need to leave earlier for an emergency? Apply for Emergency Leave: once HOD and Management approve, you can check out.";
    }

    /** @return array{date: \Illuminate\Support\Carbon, start: ?\Illuminate\Support\Carbon, end: ?\Illuminate\Support\Carbon} */
    public function currentShift(User $user): array
    {
        $schedule = $user->schedule(today());

        return $schedule?->shiftFor(now()) ?? ['date' => today(), 'start' => null, 'end' => null];
    }

    /** A day left open longer than max_open_hours becomes "missing_checkout" (goes to HR review later). */
    /** Open days older than max_open_hours: closeStaleDays() marks these missing_checkout. */
    public function staleDaysQuery(?User $user = null): Builder
    {
        return AttendanceDay::query()
            ->when($user, fn ($q) => $q->where('user_id', $user->id))
            ->where('status', 'open')
            ->where('opened_at', '<', now()->subHours((int) Setting::get('max_open_hours')));
    }

    public function closeStaleDays(?User $user = null): int
    {
        return $this->staleDaysQuery($user)
            ->get()
            ->each(function (AttendanceDay $day) {
                $day->update(['status' => 'missing_checkout', 'day_status' => 'missing_checkout']);
                ActivityLogger::audit(
                    'attendance.day_missing_checkout',
                    $day,
                    ['status' => 'open'],
                    ['status' => 'missing_checkout'],
                    'No check-out within the maximum open hours'
                );
            })
            ->count();
    }

    // ---------- scan ----------

    /**
     * @return array{ok:bool, kind:string, message:string, device_token:?string}
     */
    public function submit(User $user, Request $request): array
    {
        $this->perf = Setting::get('perf_timing_enabled') ? new PerfTimer : null;

        if (! $this->nonceValid($request->input('nonce'))) {
            return $this->result(false, 'error', 'This page expired. Please scan again.');
        }

        $state = $this->timed('state', fn () => $this->state($user));
        $action = $request->input('action', 'scan');

        if ($state['mode'] === 'checkout' && $state['too_early']) {
            return $this->result(false, 'too_early', self::tooEarlyMessage($state));
        }

        if ($state['mode'] === 'checkout' && $state['needs_confirm'] && ! $request->boolean('confirm')) {
            return $this->result(false, 'confirm', 'You checked in only a few minutes ago. Tick the box to confirm you are leaving.');
        }

        if ($state['mode'] === 'checkin' && $state['no_checkin_warning'] && ! $request->boolean('confirm')) {
            return $this->result(false, 'no_checkin',
                'No check-in found today. If you forgot to check in this morning, ask HR for a correction. '
                .'Only tick "I am starting work now" if you really are starting now.');
        }

        if ($state['mode'] === 'done' && ! ($action === 'update' && $state['can_update'])) {
            return $this->result(
                false,
                'info',
                'You already checked out at '.$state['day']->closed_at->format('H:i').'.'
            );
        }

        $challenge = $this->currentChallenge();
        session()->forget('attendance_nonce');

        $type = $state['mode'] === 'checkin' ? 'in' : 'out';

        // Two face mismatches today: no more tries, so nobody can keep retrying until a picture passes.
        // HR decides in Review (approve, or ask for a retake, which unlocks one new scan).
        $mismatches = AttendanceAttempt::where('user_id', $user->id)->where('type', $type)
            ->whereDate('server_time', today())->where('face_result', 'rejected_face_mismatch')->count();
        if ($mismatches >= self::MAX_FACE_MISMATCHES && ! $this->pendingRetake($user)) {
            return $this->result(false, 'rejected', 'Your face did not match '.$mismatches.' times today, so scanning is locked. '
                .'Please see HR: they can approve your attendance or let you scan again.');
        }

        $location = $this->timed('location', fn () => $this->checkLocation($user, $request, $type));
        $face = in_array($location['result'], ['location_permission_denied', 'retry_low_accuracy'], true)
            ? $this->faceNotRun()
            : $this->checkFace($user, $request, $type);
        // Order: GPS, then face, then liveness.
        $live = $this->timed('liveness', fn () => $this->checkLiveness($user, $type, $face, $challenge, $state['day'] ?? null));

        $attemptId = null; // for the timing log: some branches below return without attempt_id
        $transaction = function () use ($user, $request, $state, $type, $location, $face, $live, $challenge, &$attemptId) {
            [$device, $newToken, $flagNewDevice] = $this->resolveDevice($user, $request);

            $attempt = AttendanceAttempt::create([
                'user_id' => $user->id,
                'trusted_device_id' => $device->id,
                'nonce' => substr((string) $request->input('nonce'), 0, 64),
                'type' => $type,
                'started_at' => now(),
                'finished_at' => now(),
                'ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'device_time' => $this->parseDeviceTime($request->input('device_time')),
                'server_time' => now(),
                'location_result' => $location['result'],
                'distance_m' => $location['distance_m'],
                'accuracy_m' => $location['accuracy_m'],
                'location_borderline' => $location['borderline'],
                'gps_flags' => $location['flags'] ?: null,
                'face_result' => $face['result'],
                'face_score' => $face['score'],
                'liveness_result' => $live['result'],
                'liveness_score' => $live['score'],
                'flags' => [
                    'new_device' => $flagNewDevice,
                    'verification' => implode('_', array_filter([
                        'gps',
                        $face['result'] === 'not_required' ? null : 'face',
                        $live['result'] === 'not_required' ? null : 'liveness',
                    ])),
                    'challenge' => $challenge,
                ],
            ]);
            $attemptId = $attempt->id;

            if (! in_array($live['result'], ['not_required', 'not_run'], true)) {
                $attempt->livenessChecks()->create([
                    'score' => $live['score'], 'result' => $live['result'], 'challenge' => $challenge,
                    'reason' => $live['reason'], 'model_version' => $live['model_version'],
                    'signals' => $live['signals'] ?: null, 'created_at' => now(),
                ]);
            }

            if ($face['checked']) {
                $attempt->faceVerifications()->create([
                    'face_profile_id' => $face['profile_id'],
                    'selfie_path' => $face['path'],
                    'phash' => $face['phash'],
                    'frame_paths' => $face['frame_paths'] ?: null,
                    'match_score' => $face['score'],
                    'match_result' => $face['result'],
                    'failure_reason' => $face['failure_reason'],
                    'face_count' => $face['face_count'],
                    'quality' => $face['quality'],
                    'model_version' => $face['model_version'],
                    'created_at' => now(),
                ]);
            }

            foreach ($location['readings'] as $r) {
                $attempt->gpsReadings()->create([
                    'latitude' => $r['lat'],
                    'longitude' => $r['lng'],
                    'accuracy_m' => $r['accuracy'],
                    'distance_m' => $r['distance_m'] ?? null,
                    'flags' => $location['flags'] ?: null,
                    'created_at' => now(),
                ]);
            }

            // No attendance record for these two: the employee has to act first.
            if ($location['result'] === 'location_permission_denied') {
                $attempt->update(['final_result' => 'location_permission_denied']);

                return $this->result(false, 'location_denied', 'Location is blocked. Allow location for this site, then scan again.', $newToken);
            }
            if ($location['result'] === 'retry_low_accuracy') {
                $attempt->update(['final_result' => 'retry_low_accuracy']);

                return $this->result(false, 'retry', sprintf(
                    'GPS accuracy is %d m, it needs to be %d m or better. Move outside or near a window and try again (try %d of %d).',
                    (int) ceil($location['accuracy_m']), (int) Setting::get('gps_max_accuracy_m'),
                    $location['try'], (int) Setting::get('gps_max_attempts')
                ), $newToken);
            }

            if ($face['result'] === 'retry_face') {
                $attempt->update(['final_result' => 'retry_face']);

                return $this->result(false, 'retry', $this->faceReason($face).' Please try again (try '.$face['try'].' of '.(int) Setting::get('face_max_attempts').').', $newToken);
            }

            // GPS, face, liveness: verified only if all required checks pass; any rejection wins over pending.
            $locationOk = in_array($location['result'], [LocationResult::VERIFIED, 'not_required'], true);
            $faceOk = in_array($face['result'], ['face_verified', 'not_required'], true);
            $liveOk = in_array($live['result'], ['liveness_passed', 'not_required', 'not_run'], true);
            $outcome = match (true) {
                $locationOk && $faceOk && $liveOk => 'verified',
                collect([$location['result'], $face['result'], $live['result']])->contains(fn ($r) => str_starts_with($r, 'rejected')) => 'rejected',
                default => 'pending',
            };
            $failed = array_values(array_filter([
                $locationOk ? null : ['result' => $location['result'], 'reason' => $this->locationReason($location)],
                $faceOk ? null : ['result' => $face['result'], 'reason' => $this->faceReason($face)],
                $liveOk ? null : ['result' => $live['result'], 'reason' => $this->livenessReason($live)],
            ]));
            // The result that decided the outcome: a rejection if there is one, otherwise the first problem.
            $deciding = collect($failed)->first(fn ($f) => str_starts_with($f['result'], 'rejected')) ?? $failed[0] ?? null;

            $reasons = array_values(array_filter([
                $flagNewDevice ? 'New device' : null,
                $location['flags'] ? 'GPS flags: '.implode(', ', $location['flags']) : null,
                ...array_column($failed, 'reason'),
            ]));

            $message = $state['mode'] === 'checkin'
                ? $this->checkIn($user, $attempt, $device, $reasons, $outcome, $deciding)
                : $this->checkOut($user, $attempt, $state['day'], $reasons, $state['mode'] === 'done', $outcome, $deciding);

            // Only an outage is re-checked from the queue (never a real failure).
            $verifying = $locationOk && $outcome === 'pending'
                && ($face['result'] === 'pending_face_service_unavailable' || $live['result'] === 'pending_liveness_service_unavailable');

            return $this->result($outcome !== 'rejected', $outcome === 'verified' ? 'success' : ($outcome === 'pending' ? 'pending' : 'rejected'),
                $message, $newToken) + ['attempt_id' => $attempt->id, 'verifying' => $verifying];
        };
        $result = $this->timed('transaction', fn () => DB::transaction($transaction));

        // The face service was down or slow: check again from the queue, the page polls for the result.
        if (! empty($result['verifying'])) {
            RetryFaceVerification::dispatch($result['attempt_id'])
                ->delay(now()->addSeconds((int) config('attendance.face.retry_delay_seconds')));
        }

        // HR alert (off unless notifications_enabled). The scan is already saved: an alert problem must never fail it.
        if (! empty($result['attempt_id'])) {
            try {
                app(AttendanceAlertService::class)->attemptFinished($result['attempt_id']);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // Timing (off by default) must never fail a saved scan either.
        if ($this->perf && $attemptId) {
            try {
                $result['timing'] = $this->perf->finish($attemptId, $request->input('client_timing'));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $result;
    }

    /** Runs $fn, timed as $stage when perf_timing_enabled is on. */
    protected function timed(string $stage, callable $fn): mixed
    {
        return $this->perf ? $this->perf->time($stage, $fn) : $fn();
    }

    /** Check-in always; check-out unless checkout_verification_mode is gps_only. */
    public function faceRequired(string $type): bool
    {
        return $type === 'in' || Setting::get('checkout_verification_mode') !== 'gps_only';
    }

    protected function faceNotRun(): array
    {
        return ['result' => 'not_run', 'checked' => false, 'profile_id' => null, 'path' => null, 'score' => null,
            'failure_reason' => null, 'face_count' => null, 'quality' => null, 'model_version' => null, 'try' => null,
            'phash' => null, 'frame_paths' => [], 'burst' => [], 'replay' => null];
    }

    /**
     * Result: face_verified | rejected_face_mismatch | retry_face | pending_face_unclear | pending_camera_unavailable
     *         | pending_face_service_unavailable | pending_face_not_registered | not_required
     */
    protected function checkFace(User $user, Request $request, string $type): array
    {
        $out = $this->faceNotRun();

        if (! $this->faceRequired($type)) {
            return ['result' => 'not_required'] + $out;
        }

        $selfie = $request->file('selfie');
        if ($request->input('camera_error') || ! $selfie) {
            return ['result' => 'pending_camera_unavailable', 'failure_reason' => $request->input('camera_error') ?: 'no_selfie'] + $out;
        }

        $profile = $user->activeFaceProfile();
        $out['checked'] = true;
        $dir = 'face/selfies/'.now()->format('Y/m');
        $sanitizer = app(ImageSanitizer::class); // re-encoded copies: no EXIF / GPS metadata is stored
        $out['path'] = $this->timed('sanitize', fn () => $sanitizer->store($selfie, $dir));

        // Rest of the liveness burst. Stored too, so an outage re-check can run liveness later.
        $extra = array_slice((array) $request->file('frames', []), 0, (int) config('attendance.liveness.burst_max_frames') - 1);
        $out['frame_paths'] = $this->timed('sanitize', fn () => array_map(fn ($f) => $sanitizer->store($f, $dir), $extra));
        $out['burst'] = array_merge([$selfie->getRealPath()], array_map(fn ($f) => $f->getRealPath(), $extra));

        $replay = $this->timed('replay', fn () => $this->replayGuard->check($user, $out['burst']));
        $out['phash'] = $replay['phash'];
        $out['replay'] = $replay['reason'];

        if (! $profile) {
            return ['result' => 'pending_face_not_registered', 'failure_reason' => 'not_registered'] + $out;
        }
        $out['profile_id'] = $profile->id;

        try {
            $match = $this->timed('compare', fn () => $this->faces->compare($profile->embedding_encrypted, $selfie->getRealPath()));
        } catch (FaceServiceUnavailable) {
            return ['result' => 'pending_face_service_unavailable', 'failure_reason' => 'service_unavailable'] + $out;
        }

        return $this->classifyFace($match, $user, $type) + $out;
    }

    /**
     * Check-in: always. Check-out by checkout_verification_mode: full = always, gps_only = never,
     * gps_and_face = only if the morning liveness score was borderline (or missing).
     */
    public function livenessRequired(string $type, ?AttendanceDay $day = null): bool
    {
        if ($type === 'in') {
            return true;
        }

        return match (Setting::get('checkout_verification_mode')) {
            'gps_only' => false,
            'gps_and_face' => $this->morningLivenessBorderline($day),
            default => true,
        };
    }

    protected function morningLivenessBorderline(?AttendanceDay $day): bool
    {
        $score = $day?->checkIn?->attempt_id ? AttendanceAttempt::whereKey($day->checkIn->attempt_id)->value('liveness_score') : null;

        return $score === null
            || (float) $score < (float) Setting::get('liveness_min_score') + (float) Setting::get('liveness_borderline_margin');
    }

    /**
     * Result: liveness_passed | rejected_liveness | pending_liveness_service_unavailable | not_required
     *         | not_run (no usable selfie or face step not finished: the face result decides)
     */
    protected function checkLiveness(User $user, string $type, array $face, string $challenge, ?AttendanceDay $day): array
    {
        $out = ['result' => 'not_run', 'score' => null, 'reason' => null, 'model_version' => null, 'signals' => []];

        if (! $this->livenessRequired($type, $day)) {
            return ['result' => 'not_required'] + $out;
        }
        if (! $face['checked'] || $face['burst'] === []) {
            return $out;
        }
        // Re-used or injected pictures are rejected even if the face service is down.
        if ($face['replay']) {
            return ['result' => 'rejected_liveness', 'reason' => $face['replay']] + $out;
        }
        if (! in_array($face['result'], ['face_verified', 'rejected_face_mismatch'], true)) {
            return $out;
        }

        try {
            $result = $this->liveness->check($face['burst'][0], ['frames' => $face['burst'], 'challenge' => $challenge]);
        } catch (LivenessServiceUnavailable) {
            return ['result' => 'pending_liveness_service_unavailable', 'reason' => 'service_unavailable'] + $out;
        }

        return $this->livenessOutcome($result);
    }

    public function livenessOutcome(LivenessResult $result): array
    {
        return [
            'result' => $result->passed ? 'liveness_passed' : 'rejected_liveness',
            'score' => round($result->score, 4),
            'reason' => $result->passed ? null : ($result->reason ?: 'low_score'),
            'model_version' => $result->modelVersion,
            'signals' => $result->signals,
        ];
    }

    public function livenessReason(array $live): string
    {
        if ($live['result'] === 'pending_liveness_service_unavailable') {
            return 'Liveness service unavailable';
        }

        return match ($live['reason']) {
            'duplicate_image' => 'This selfie was already used before',
            'identical_frames', 'exif_present', 'inconsistent_frames' => 'The picture does not come from a live camera',
            'challenge_failed' => 'The requested movement (blink / turn head) was not seen',
            default => sprintf('Liveness check failed, photo or screen suspected (score %.2f)', (float) $live['score']),
        };
    }

    /** Turns a match into a result. Also used by the retry job after an outage. */
    public function classifyFace(FaceMatchResult $match, User $user, string $type): array
    {
        $unclear = match (true) {
            $match->faceCount === 0 => 'no_face',
            $match->faceCount > 1 => 'multiple_faces',
            $match->quality < (float) Setting::get('face_min_quality') => 'low_quality',
            default => null,
        };

        $base = ['score' => round($match->score, 4), 'face_count' => $match->faceCount, 'quality' => round($match->quality, 4),
            'model_version' => $match->modelVersion, 'failure_reason' => $unclear, 'try' => null];

        if ($unclear) {
            $try = $this->recentRetries($user, $type, 'retry_face') + 1;

            return ['result' => $try >= (int) Setting::get('face_max_attempts') ? 'pending_face_unclear' : 'retry_face', 'try' => $try] + $base;
        }

        return ['result' => $match->matched ? 'face_verified' : 'rejected_face_mismatch',
            'failure_reason' => $match->matched ? null : 'mismatch'] + $base;
    }

    /**
     * Applies a face result that arrived later (RetryFaceVerification) to a record that went pending only because
     * the face service was unavailable. Matched -> normal status; mismatch -> rejected for HR; unclear -> stays pending.
     */
    public function applyFaceRetry(AttendanceAttempt $attempt, FaceProfile $profile, string $selfiePath, FaceMatchResult $match, ?LivenessResult $liveness = null): string
    {
        return DB::transaction(function () use ($attempt, $profile, $selfiePath, $match, $liveness) {
            $face = $this->classifyFace($match, $attempt->user, $attempt->type);
            if ($face['result'] === 'retry_face') {
                $face['result'] = 'pending_face_unclear'; // the employee is gone, nobody can take another selfie
            }

            $attempt->faceVerifications()->create([
                'face_profile_id' => $profile->id, 'selfie_path' => $selfiePath, 'match_score' => $face['score'],
                'match_result' => $face['result'], 'failure_reason' => $face['failure_reason'], 'face_count' => $face['face_count'],
                'quality' => $face['quality'], 'model_version' => $face['model_version'], 'created_at' => now(),
            ]);

            $record = AttendanceRecord::with('day')->where('attempt_id', $attempt->id)->first();
            if (! $record || $record->status !== 'pending_verification') {
                return 'unchanged';
            }

            $live = $liveness ? $this->livenessOutcome($liveness) : null;
            if ($live) {
                $attempt->livenessChecks()->create([
                    'score' => $live['score'], 'result' => $live['result'], 'challenge' => $attempt->flags['challenge'] ?? 'none',
                    'reason' => $live['reason'], 'model_version' => $live['model_version'], 'signals' => $live['signals'] ?: null,
                    'created_at' => now(),
                ]);
            }
            $attempt->update(['face_result' => $face['result'], 'face_score' => $face['score']]
                + ($live ? ['liveness_result' => $live['result'], 'liveness_score' => $live['score']] : []));

            $old = $record->only(['status', 'needs_review', 'review_reason']);
            $reasons = array_values(array_filter(explode('; ', (string) $record->review_reason),
                fn ($r) => $r !== '' && ! in_array($r, ['Face service unavailable', 'Liveness service unavailable'], true)));
            $day = $record->day;
            $status = 'pending_verification';

            if ($face['result'] === 'face_verified' && $live && $live['result'] === 'rejected_liveness') {
                $status = 'rejected';
                $reasons[] = $this->livenessReason($live);
                $face['result'] = 'rejected_liveness'; // becomes the attempt's final result below
            } elseif ($face['result'] === 'face_verified') {
                if ($record->type === 'in') {
                    $schedule = $attempt->user->schedule($day->work_date);
                    $late = $schedule && $record->server_time->gt($schedule->shiftOn($day->work_date)['start']->addMinutes((int) $schedule->grace_minutes));
                    $status = $late ? 'present_late' : 'present_on_time';
                    $day->update(['day_status' => $late ? 'late' : 'present']);
                } else {
                    $status = $day->expected_end_at && $record->server_time->lt($day->expected_end_at) ? 'early_departure' : 'checked_out';
                }
            } else {
                $status = $face['result'] === 'rejected_face_mismatch' ? 'rejected' : 'pending_verification';
                $reasons[] = $this->faceReason($face);
            }

            $record->update(['status' => $status, 'needs_review' => $reasons !== [], 'review_reason' => $reasons ? substr(implode('; ', $reasons), 0, 255) : null]);
            $attempt->update(['final_result' => $face['result'] === 'face_verified' ? $status : $face['result']]);

            ActivityLogger::audit('attendance.verification_retry_result', $record, $old, $record->only(array_keys($old)),
                'Face / liveness check repeated after the service was unavailable');

            return $face['result'];
        });
    }

    /** HR asked this employee to scan again (review queue "retake") in the last 24 h and they have not scanned since. */
    public function pendingRetake(User $user): ?AttendanceRecord
    {
        $retake = AttendanceRecord::where('user_id', $user->id)->where('review_decision', 'retake')
            ->where('reviewed_at', '>=', now()->subDay())->latest('reviewed_at')->first();

        return $retake && ! AttendanceAttempt::where('user_id', $user->id)->where('server_time', '>', $retake->reviewed_at)->exists()
            ? $retake : null;
    }

    /** What the "Verifying..." screen shows while polling. */
    public function attemptStatus(AttendanceAttempt $attempt): array
    {
        if (in_array($attempt->final_result, ['pending_face_service_unavailable', 'pending_liveness_service_unavailable'], true)) {
            return ['done' => false, 'message' => 'Verifying your face...'];
        }

        $record = AttendanceRecord::where('attempt_id', $attempt->id)->first();

        return ['done' => true, 'message' => match ($record?->status) {
            'present_on_time', 'present_late', 'checked_out', 'early_departure' => 'Verified. Your '.($attempt->type === 'in' ? 'check-in' : 'check-out').' at '.$record->server_time->format('H:i').' is recorded.',
            'rejected' => 'Your face could not be verified (no match or no live person). HR will review this scan.',
            default => 'Could not be verified automatically. HR will review this scan.',
        }];
    }

    public function faceReason(array $face): string
    {
        return match ($face['result']) {
            'rejected_face_mismatch' => sprintf('Face does not match the registered face (score %.2f)', $face['score']),
            'retry_face', 'pending_face_unclear' => match ($face['failure_reason']) {
                'no_face' => 'No face found in the selfie.',
                'multiple_faces' => 'More than one face in the selfie.',
                default => 'Selfie is too dark or blurry.',
            },
            'pending_camera_unavailable' => 'Camera not available',
            'pending_face_service_unavailable' => 'Face service unavailable',
            'pending_face_not_registered' => 'Face not registered',
            default => 'Face not verified',
        };
    }

    /** Check-in always needs location. Check-out: every checkout_verification_mode (full, gps_and_face, gps_only) includes GPS. */
    public function locationRequired(string $type): bool
    {
        return $type === 'in' || in_array(Setting::get('checkout_verification_mode'), ['full', 'gps_and_face', 'gps_only'], true);
    }

    /**
     * Runs the location check. Result is one of: location_verified, rejected_outside_radius, pending_low_accuracy,
     * pending_location_unavailable, pending_office_not_configured, retry_low_accuracy, location_permission_denied, not_required.
     */
    protected function checkLocation(User $user, Request $request, string $type): array
    {
        $out = ['result' => 'not_required', 'distance_m' => null, 'accuracy_m' => null, 'borderline' => false,
            'flags' => [], 'readings' => [], 'try' => null];

        if (! $this->locationRequired($type)) {
            return $out;
        }

        $readings = (array) $request->attributes->get('gps_readings', []);

        if ($request->input('gps_error') === 'denied' && $readings === []) {
            return ['result' => 'location_permission_denied'] + $out;
        }

        $result = $this->locationVerifier->verify($readings, [
            'latitude' => Setting::get('office_latitude') !== null ? (float) Setting::get('office_latitude') : null,
            'longitude' => Setting::get('office_longitude') !== null ? (float) Setting::get('office_longitude') : null,
            'radius_m' => (float) Setting::get('gps_radius_m'),
            'max_accuracy_m' => (float) Setting::get('gps_max_accuracy_m'),
        ]);

        $out = [
            'result' => $result->result,
            'distance_m' => $result->distanceM,
            'accuracy_m' => $result->accuracyM,
            'borderline' => $result->borderline,
            'flags' => $this->gpsFlags->detect($user, $readings, $request->userAgent()),
            'readings' => $result->readings,
            'try' => null,
        ];

        if ($result->result === LocationResult::LOW_ACCURACY) {
            $out['try'] = $this->recentRetries($user, $type, 'retry_low_accuracy') + 1;
            $out['result'] = $out['try'] >= (int) Setting::get('gps_max_attempts') ? 'pending_low_accuracy' : 'retry_low_accuracy';
        }

        return $out;
    }

    /** Retries of one kind (retry_low_accuracy / retry_face) since the last real attempt, inside the retry window. */
    protected function recentRetries(User $user, string $type, string $kind): int
    {
        $since = now()->subMinutes((int) config('attendance.gps.retry_window_minutes'));
        $lastReal = AttendanceAttempt::where('user_id', $user->id)->where('type', $type)
            ->where('server_time', '>=', $since)
            ->whereNotIn('final_result', ['retry_low_accuracy', 'retry_face'])
            ->max('server_time');

        return AttendanceAttempt::where('user_id', $user->id)->where('type', $type)
            ->where('final_result', $kind)
            ->where('server_time', '>=', $lastReal ?? $since)
            ->count();
    }

    protected function locationReason(array $location): string
    {
        return match ($location['result']) {
            LocationResult::OUTSIDE_RADIUS => sprintf('Outside office radius: %d m away (limit %d m)', (int) round($location['distance_m']), (int) Setting::get('gps_radius_m')),
            'pending_low_accuracy' => sprintf('GPS accuracy too low after %d tries (%d m)', (int) Setting::get('gps_max_attempts'), (int) ceil($location['accuracy_m'])),
            LocationResult::NOT_CONFIGURED => 'Office location is not configured',
            default => 'Location unavailable',
        };
    }

    /**
     * verified -> present_on_time / present_late (reuses an unverified day of the same shift date)
     * rejected -> record "rejected", day "unverified": not open, so the employee can walk in and scan again
     * pending  -> record "pending_verification", day open (evening check-out still works), HR reviews it
     */
    protected function checkIn(User $user, AttendanceAttempt $attempt, TrustedDevice $device, array $reasons, string $outcome, ?array $failure): string
    {
        $schedule = $user->schedule(today());
        $shift = $this->currentShift($user);
        $late = $schedule && now()->gt($shift['start']->copy()->addMinutes((int) $schedule->grace_minutes));

        $status = match ($outcome) {
            'verified' => $late ? 'present_late' : 'present_on_time',
            'rejected' => 'rejected',
            default => 'pending_verification',
        };

        // work_date is the date the shift started, so 00:30 on a 22:00 night shift belongs to yesterday.
        $day = AttendanceDay::where('user_id', $user->id)
            ->whereDate('work_date', $shift['date'])
            ->where('status', 'unverified')
            ->latest('id')
            ->first() ?? new AttendanceDay(['user_id' => $user->id, 'work_date' => $shift['date']]);

        $previousCheckIn = $day->check_in_record_id;

        $day->fill([
            'opened_at' => now(),
            'trusted_device_id' => $device->id,
            'expected_end_at' => $shift['end'],
            'status' => $outcome === 'rejected' ? 'unverified' : 'open',
            'day_status' => $outcome === 'verified' ? ($late ? 'late' : 'present') : 'pending_review',
        ])->save();

        $record = $this->makeRecord($user, $day, $attempt, 'in', $status, $reasons);
        if ($previousCheckIn) {
            AttendanceRecord::whereKey($previousCheckIn)->update(['superseded_at' => now()]);
        }
        $day->update(['check_in_record_id' => $record->id]);
        $attempt->update(['final_result' => $outcome === 'verified' ? $status : $failure['result']]);

        return match ($outcome) {
            'verified' => 'Checked in at '.now()->format('H:i').($late ? ' (late).' : ' (on time).'),
            'rejected' => 'Check-in not accepted: '.rtrim(lcfirst($failure['reason']), '.').'. Scan again at the office. HR can see this attempt.',
            default => 'Checked in at '.now()->format('H:i').', but it could not be fully verified ('.rtrim(lcfirst($failure['reason']), '.').'). HR will review it.',
        };
    }

    /**
     * verified -> checked_out / early_departure
     * rejected -> record kept for HR, day stays open so the employee can scan again from the office
     * pending  -> day closes with a "pending_verification" check-out that HR reviews
     */
    protected function checkOut(User $user, AttendanceAttempt $attempt, AttendanceDay $day, array $reasons, bool $isUpdate, string $outcome, ?array $failure): string
    {
        $early = $day->expected_end_at && now()->lt($day->expected_end_at);
        $status = match ($outcome) {
            'verified' => $early ? 'early_departure' : 'checked_out',
            'rejected' => 'rejected',
            default => 'pending_verification',
        };

        $record = $this->makeRecord($user, $day, $attempt, 'out', $status, $reasons);

        if ($outcome === 'rejected') {
            $attempt->update(['final_result' => $failure['result']]);

            return 'Check-out not accepted: '.rtrim(lcfirst($failure['reason']), '.').'. Scan again at the office. HR can see this attempt.';
        }

        $oldOutId = $day->check_out_record_id;
        $oldClosedAt = $day->closed_at;

        if ($oldOutId) {
            AttendanceRecord::whereKey($oldOutId)->update(['superseded_at' => now()]);
        }

        // Leaving during a break ends the break at check-out.
        $day->breaks()->whereNull('ended_at')->update(['ended_at' => now(), 'source' => 'auto_checkout']);
        $breakMinutes = (int) $day->breaks()->get()->sum(fn ($b) => abs($b->started_at->diffInMinutes($b->ended_at)));

        $day->update([
            'check_out_record_id' => $record->id,
            'closed_at' => now(),
            'break_minutes' => $breakMinutes,
            'total_minutes' => max(0, (int) abs($day->opened_at->diffInMinutes(now())) - $breakMinutes),
            'status' => 'closed',
        ]);

        $attempt->update(['final_result' => $outcome === 'verified' ? $status : $failure['result']]);

        if ($isUpdate) {
            ActivityLogger::audit(
                'attendance.checkout_updated',
                $day,
                ['closed_at' => $oldClosedAt?->toDateTimeString()],
                ['closed_at' => now()->toDateTimeString()],
                'Employee updated check-out inside the update window'
            );
        }

        $worked = ' Worked '.intdiv($day->total_minutes, 60).'h '.($day->total_minutes % 60).'m.';

        return $outcome === 'verified'
            ? 'Checked out at '.now()->format('H:i').($early ? ' (early departure).' : '.').$worked
            : 'Checked out at '.now()->format('H:i').', but it could not be fully verified ('.rtrim(lcfirst($failure['reason']), '.').'). HR will review it.'.$worked;
    }

    protected function makeRecord(User $user, AttendanceDay $day, AttendanceAttempt $attempt, string $type, string $status, array $reasons): AttendanceRecord
    {
        return AttendanceRecord::create([
            'user_id' => $user->id,
            'attendance_day_id' => $day->id,
            'attempt_id' => $attempt->id,
            'type' => $type,
            'server_time' => now(),
            'status' => $status,
            'source' => 'auto',
            'needs_review' => $reasons !== [],
            'review_reason' => $reasons ? substr(implode('; ', $reasons), 0, 255) : null,
        ]);
    }

    // ---------- "My attendance" ----------

    /**
     * One month for one employee: a status per calendar date plus totals. Only ever called with the logged-in user.
     *
     * @return array{dates: array<string, array{date: Carbon, status: ?string, day: ?AttendanceDay}>, totals: array<string,int>}
     */
    public function monthSummary(User $user, Carbon $month): array
    {
        $from = $month->copy()->startOfMonth();
        $to = $month->copy()->endOfMonth();

        $days = AttendanceDay::with(['checkIn', 'checkOut'])
            ->where('user_id', $user->id)
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString().' 23:59:59'])
            ->orderBy('work_date')->orderBy('id')
            ->get()
            ->keyBy(fn ($d) => $d->work_date->toDateString()); // latest row of a date wins

        $leaves = Leave::where('user_id', $user->id)->where('status', 'approved')
            ->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->get();
        $holidays = Holiday::whereBetween('date', [$from->toDateString(), $to->toDateString().' 23:59:59'])
            ->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', $user->department_id))
            ->get()->map(fn ($h) => $h->date->toDateString())->all();

        $dates = [];
        $totals = array_fill_keys(['present', 'late', 'absent', 'on_leave', 'holiday', 'missing_checkout', 'pending_review'], 0);
        $totals['worked_minutes'] = 0;

        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $key = $d->toDateString();
            $day = $days->get($key);
            // Leave counts on working days only: holidays and off days inside a leave are not leave days.
            $onLeave = $leaves->contains(fn ($l) => $d->between($l->start_date, $l->end_date));
            $over = UnpaidLeave::dayOver($d, $user->schedule($d));
            $status = $day?->day_status
                ?? (in_array($key, $holidays, true) ? 'holiday' : null)
                ?? ($onLeave && $this->isWorkingDay($user, $d) ? 'on_leave' : null)
                // Working hours over, with no check-in, from the start date on: unpaid leave.
                ?? ($over && $key >= UnpaidLeave::since($user) && $this->isWorkingDay($user, $d) ? 'absent' : null);
            // Checked in but no check-out once the working hours are over: unpaid leave too.
            if (UnpaidLeave::noCheckOut($day, $status) && $over && $key >= UnpaidLeave::since($user) && ! $onLeave
                && ! in_array($key, $holidays, true) && $this->isWorkingDay($user, $d)) {
                $status = 'absent';
            }
            // Leave approved after the nightly close wrote "absent" (not in a locked pay period): it is leave.
            if ($status === 'absent' && $day && ! $day->check_in_record_id && $onLeave && ! UnpaidLeave::isLocked($key)) {
                $status = 'on_leave';
            }

            $bucket = $status === 'authorized_absence' ? 'on_leave' : $status; // authorised absence counts like leave
            if ($bucket && isset($totals[$bucket])) {
                $totals[$bucket]++;
            }
            $totals['worked_minutes'] += (int) $day?->total_minutes;
            $dates[$key] = ['date' => $d->copy(), 'status' => $status, 'day' => $day];
        }

        return ['dates' => $dates, 'totals' => $totals];
    }

    // ---------- breaks (setting breaks_enabled, off by default) ----------

    /** @return array{ok:bool, kind:string, message:string, device_token:?string} */
    public function toggleBreak(User $user, Request $request): array
    {
        if (! Setting::get('breaks_enabled')) {
            return $this->result(false, 'error', 'Breaks are not recorded in this company.');
        }
        if (! $this->nonceValid($request->input('nonce'))) {
            return $this->result(false, 'error', 'This page expired. Please try again.');
        }

        $state = $this->state($user);
        if ($state['mode'] !== 'checkout') {
            return $this->result(false, 'error', 'Check in first.');
        }

        session()->forget('attendance_nonce');
        $open = $state['open_break'];

        if ($request->input('break') === 'end') {
            if (! $open) {
                return $this->result(false, 'info', 'You are not on a break.');
            }
            $open->update(['ended_at' => now()]);

            return $this->result(true, 'success', 'Break ended at '.now()->format('H:i').'.');
        }

        if ($open) {
            return $this->result(false, 'info', 'You are already on a break since '.$open->started_at->format('H:i').'.');
        }
        $state['day']->breaks()->create(['started_at' => now(), 'source' => 'employee']);

        return $this->result(true, 'success', 'Break started at '.now()->format('H:i').'.');
    }

    // ---------- trusted device ----------

    /** @return array{0:TrustedDevice,1:?string,2:bool} device, new cookie token (if issued), flag as new device */
    protected function resolveDevice(User $user, Request $request): array
    {
        $token = $request->cookie(config('attendance.device_cookie'));

        if ($token) {
            $device = TrustedDevice::where('user_id', $user->id)
                ->where('device_token_hash', hash('sha256', $token))
                ->whereNull('revoked_at')
                ->first();

            if ($device) {
                $device->update(['last_seen_at' => now()]);

                return [$device, null, false];
            }
        }

        // The very first device an employee ever uses is trusted silently.
        // Any later new device is trusted too but flagged for HR.
        $hadDevices = TrustedDevice::where('user_id', $user->id)->whereNull('revoked_at')->exists();
        $newToken = Str::random(64);

        $device = TrustedDevice::create([
            'user_id' => $user->id,
            'device_token_hash' => hash('sha256', $newToken),
            'label' => Str::limit((string) $request->userAgent(), 120, ''),
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        return [$device, $newToken, $hadDevices];
    }

    protected function parseDeviceTime(?string $value): ?Carbon
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function result(bool $ok, string $kind, string $message, ?string $deviceToken = null): array
    {
        return ['ok' => $ok, 'kind' => $kind, 'message' => $message, 'device_token' => $deviceToken];
    }

    /** The employee's schedule for that date says it is a working day (no schedule: Monday to Friday). */
    private function isWorkingDay(User $user, Carbon $date): bool
    {
        $schedule = $user->schedule($date);

        return $schedule ? $schedule->isWorkingDay($date) : $date->isWeekday();
    }
}
