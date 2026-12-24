<?php

namespace App\Services;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceRecord;
use App\Models\FaceProfile;
use App\Models\Holiday;
use App\Models\Kiosk;
use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\Face\BrowserFaceVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * R27 kiosk check-in: one shared, paired device at the office; the face says who it is (1:N), the person confirms,
 * and the scan is saved for THAT employee through the phone's own state() / checkIn() / checkOut() / checkLiveness()
 * (this class extends AttendanceService and never changes the phone path).
 *
 *   identify(): face code of one frame -> best of all active employees' faces. Must score >= kiosk_match_threshold
 *               and be kiosk_match_margin ahead of the second best. Returns "Is this you? ID - Name" + what happens next,
 *               and keeps a 60-second claim (employee + kiosk) and a fresh nonce in the session.
 *   confirm():  a fresh burst taken after the tap; its face code must match the claimed employee again; liveness as on
 *               the phone. GPS / QR are not used: the paired device (+ optional IP list) is the place.
 *               Pilot (kiosk_auto_verify OFF): every scan is saved "pending" for HR with its real time.
 *
 * shortcut: like the phone (BrowserFaceVerifier), the face code is made in the kiosk's browser. A tampered kiosk could
 * send a code made from a photo; device binding, the stored selfies and HR review are the protection on cPanel.
 */
class KioskAttendanceService extends AttendanceService
{
    public const CLAIM_SECONDS = 60;

    private const UNKNOWN_WINDOW_SECONDS = 120;

    public function identify(Kiosk $kiosk, Request $request): array
    {
        $pauseKey = 'kiosk-pause:'.$kiosk->id;
        if (RateLimiter::tooManyAttempts($pauseKey, 1)) {
            return ['result' => 'paused', 'message' => 'Too many tries. Please wait a minute, or use your phone.',
                'seconds' => RateLimiter::availableIn($pauseKey)];
        }
        session()->forget('kiosk_claim');

        $faces = new BrowserFaceVerifier;
        $posted = $faces->embed('');
        if ($posted->faceCount > 1 || (int) $request->input('face_count') > 1) {
            return ['result' => 'several', 'message' => 'One person at a time, please.'];
        }
        if ($posted->faceCount !== 1) {
            return ['result' => 'no_face', 'message' => 'Look straight at the camera, please.'];
        }
        if ($posted->quality < (float) Setting::get('kiosk_min_quality')) {
            return ['result' => 'unclear', 'message' => 'Look straight at the camera in good light, please.'];
        }

        $scored = $this->candidates()->map(fn (FaceProfile $p) => ['profile' => $p, 'score' => $faces->compare($p->embedding_encrypted, '')->score])
            ->sortByDesc('score')->values();
        $best = $scored->first();
        $margin = $best ? $best['score'] - ($scored->get(1)['score'] ?? 0.0) : 0.0;
        $user = $best['profile']->user ?? null;

        if (! $best || $best['score'] < (float) Setting::get('kiosk_match_threshold')
            || ($scored->count() > 1 && $margin < (float) Setting::get('kiosk_match_margin'))) {
            ActivityLogger::access('kiosk_identify', null, 'unknown kiosk '.$kiosk->id);

            return $this->notRecognised($kiosk, $pauseKey);
        }
        RateLimiter::clear('kiosk-unknown:'.$kiosk->id);
        ActivityLogger::access('kiosk_identify', $user->id, 'match kiosk '.$kiosk->id);

        if (! $user->can('use-attendance')) {
            return ['result' => 'not_allowed', 'message' => 'Your account cannot use attendance. Please see HR.'];
        }

        $state = $this->state($user);
        $next = match (true) {
            $state['mode'] === 'done' => 'done',
            $state['mode'] === 'checkout' && ! empty($state['too_early']) => 'too_early',
            default => $state['mode'],
        };
        $nonce = $this->issueNonce();
        session(['kiosk_claim' => ['user_id' => $user->id, 'kiosk_id' => $kiosk->id, 'expires_at' => now()->addSeconds(self::CLAIM_SECONDS)->timestamp,
            'score' => round($best['score'], 4), 'margin' => round($margin, 4)]]);

        return [
            'result' => 'match',
            'label' => $user->label(),
            'next' => $next, // checkin | checkout | done | too_early
            'message' => match ($next) {
                'done' => 'You already checked out at '.$state['day']->closed_at->format('H:i').'.',
                'too_early' => self::tooEarlyMessage($state),
                default => null,
            },
            'warnings' => $this->warnings($user, $state),
            'nonce' => $nonce,
            'challenge' => $this->currentChallenge(),
            'burst' => $this->livenessRequired($next === 'checkin' ? 'in' : 'out', $state['day'] ?? null),
        ];
    }

    /** @return array{ok: bool, kind: string, message: string} */
    public function confirm(Kiosk $kiosk, Request $request): array
    {
        $claim = session('kiosk_claim');
        $again = ['ok' => false, 'kind' => 'expired', 'message' => 'That took too long. Please scan again.'];
        if (! is_array($claim) || (int) $claim['kiosk_id'] !== $kiosk->id || now()->timestamp > (int) $claim['expires_at']
            || ! $this->nonceValid($request->input('nonce'))) {
            return $again;
        }
        $user = User::active()->find($claim['user_id']);
        if (! $user) {
            return $again;
        }

        // Counted per kiosk + employee, not per user account (a queue of people shares one device).
        $limitKey = 'kiosk-scan:'.$kiosk->id.':'.$user->id;
        if (RateLimiter::tooManyAttempts($limitKey, (int) Setting::get('kiosk_scans_per_employee_per_minute'))) {
            return ['ok' => false, 'kind' => 'error', 'message' => 'Too many scans. Please wait a minute.'];
        }
        RateLimiter::hit($limitKey, 60);

        $state = $this->state($user);
        if ($state['mode'] === 'done') {
            return ['ok' => false, 'kind' => 'info', 'message' => 'You already checked out at '.$state['day']->closed_at->format('H:i').'.'];
        }
        if ($state['mode'] === 'checkout' && ! empty($state['too_early'])) {
            return ['ok' => false, 'kind' => 'too_early', 'message' => self::tooEarlyMessage($state)];
        }
        $challenge = $this->currentChallenge();
        session()->forget(['attendance_nonce', 'kiosk_claim']);
        $type = $state['mode'] === 'checkin' ? 'in' : 'out';

        // The fresh picture taken after the tap must be the same person (someone else may have stepped in).
        $profile = $user->activeFaceProfile();
        $faces = new BrowserFaceVerifier;
        $match = $profile ? $faces->compare($profile->embedding_encrypted, '') : null;
        if (! $match || $match->faceCount !== 1 || $match->score < (float) Setting::get('kiosk_match_threshold')) {
            ActivityLogger::access('kiosk_confirm', $user->id, 'face changed kiosk '.$kiosk->id);

            return ['ok' => false, 'kind' => 'error', 'message' => 'We could not confirm it is you. Please scan again, one person at a time.'];
        }

        $face = $this->kioskFace($request, $profile, $match);
        $live = $this->checkLiveness($user, $type, $face, $challenge, $state['day'] ?? null);
        $auto = (bool) Setting::get('kiosk_auto_verify');

        $saved = DB::transaction(function () use ($kiosk, $request, $user, $state, $type, $face, $live, $challenge, $claim, $auto) {
            $attempt = AttendanceAttempt::create([
                'user_id' => $user->id,
                'trusted_device_id' => null, // no "New device" flags: the kiosk is a known, paired device
                'kiosk_id' => $kiosk->id,
                'match_margin' => $claim['margin'],
                'nonce' => substr((string) $request->input('nonce'), 0, 64),
                'type' => $type,
                'started_at' => now(),
                'finished_at' => now(),
                'ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'device_time' => $this->parseDeviceTime($request->input('device_time')),
                'server_time' => now(),
                'location_result' => 'not_required', // the paired device is the place (GPS / QR not used at a kiosk)
                'face_result' => $face['result'],
                'face_score' => $face['score'],
                'liveness_result' => $live['result'],
                'liveness_score' => $live['score'],
                'flags' => [
                    'new_device' => false,
                    'kiosk' => $kiosk->name,
                    'verification' => implode('_', array_filter(['kiosk', 'face', $live['result'] === 'not_required' ? null : 'liveness'])),
                    'challenge' => $challenge,
                ],
            ]);
            if (! in_array($live['result'], ['not_required', 'not_run'], true)) {
                $attempt->livenessChecks()->create(['score' => $live['score'], 'result' => $live['result'], 'challenge' => $challenge,
                    'reason' => $live['reason'], 'model_version' => $live['model_version'], 'signals' => $live['signals'] ?: null, 'created_at' => now()]);
            }
            $attempt->faceVerifications()->create([
                'face_profile_id' => $face['profile_id'], 'selfie_path' => $face['path'], 'phash' => $face['phash'],
                'frame_paths' => $face['frame_paths'] ?: null, 'match_score' => $face['score'], 'match_result' => $face['result'],
                'failure_reason' => null, 'face_count' => $face['face_count'], 'quality' => $face['quality'],
                'model_version' => $face['model_version'], 'created_at' => now(),
            ]);

            $liveOk = in_array($live['result'], ['liveness_passed', 'not_required', 'not_run'], true);
            $outcome = match (true) {
                str_starts_with($live['result'], 'rejected') => 'rejected',
                $liveOk && $auto => 'verified',
                default => 'pending',
            };
            $failure = match (true) {
                ! $liveOk => ['result' => $live['result'], 'reason' => $this->livenessReason($live)],
                $outcome === 'pending' => ['result' => 'pending_kiosk_review', 'reason' => 'Kiosk scan, waiting for HR (pilot)'],
                default => null,
            };
            $reasons = $outcome === 'verified' ? [] : ['Kiosk: '.$kiosk->name, $failure['reason']];

            $type === 'in'
                ? $this->checkIn($user, $attempt, new TrustedDevice, $reasons, $outcome, $failure)
                : $this->checkOut($user, $attempt, $state['day'], $reasons, false, $outcome, $failure);
            AttendanceRecord::where('attempt_id', $attempt->id)->update(['source' => 'kiosk']);

            return [$attempt->id, $outcome];
        });
        [$id, $outcome] = $saved;

        try {
            app(AttendanceAlertService::class)->attemptFinished($id); // HR alerts (off unless switched on); never fails the scan
        } catch (\Throwable $e) {
            report($e);
        }

        $at = now()->format('H:i');
        $what = $type === 'in' ? 'Check-in' : 'Check-out';

        return match ($outcome) {
            'verified' => ['ok' => true, 'kind' => 'success', 'message' => $what.' saved at '.$at.'. Thank you.'],
            'pending' => ['ok' => true, 'kind' => 'pending', 'message' => $what.' recorded at '.$at.', waiting for HR.'],
            default => ['ok' => false, 'kind' => 'rejected', 'message' => $what.' not accepted: '.lcfirst($this->livenessReason($live)).'. Use your phone or ask HR.'],
        };
    }

    /** Active face profiles of active, not archived employees (browser-made codes only, like the HR "who is this?" tool). */
    private function candidates()
    {
        return FaceProfile::active()->where('model_version', BrowserFaceVerifier::MODEL)
            ->whereHas('user', fn ($q) => $q->active())->with('user')->get();
    }

    private function notRecognised(Kiosk $kiosk, string $pauseKey): array
    {
        $key = 'kiosk-unknown:'.$kiosk->id;
        RateLimiter::hit($key, self::UNKNOWN_WINDOW_SECONDS);
        if (RateLimiter::attempts($key) >= (int) Setting::get('kiosk_unknown_limit')) {
            RateLimiter::clear($key);
            RateLimiter::hit($pauseKey, (int) Setting::get('kiosk_pause_seconds'));
        }

        return ['result' => 'unknown', 'message' => "We couldn't recognise you. Use your phone or ask HR."];
    }

    /** Same information lines the person would want before saving: leave, holiday, late first scan. */
    private function warnings(User $user, array $state): array
    {
        $today = today()->toDateString();
        $leave = Leave::where('user_id', $user->id)->where('status', 'approved')
            ->whereDate('start_date', '<=', $today)->whereDate('end_date', '>=', $today)->latest('id')->first();
        $holiday = Holiday::whereDate('date', $today)
            ->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', $user->department_id))->first();

        return array_values(array_filter([
            $leave ? 'You are on approved leave today ('.(LeaveType::labels()[$leave->type] ?? $leave->type).'). Saving still records your attendance.' : null,
            $holiday ? 'Today is a holiday ('.$holiday->name.'). Saving still records your attendance.' : null,
            ($state['mode'] === 'checkin' && ! empty($state['no_checkin_warning']))
                ? 'No check-in found today. Only check in if you are starting work now; forgot this morning? Ask HR for a correction.' : null,
        ]));
    }

    /**
     * The face part of a kiosk scan, in the shape checkLiveness() expects. Pictures are re-encoded and stored like the
     * phone's. Replay: the burst checks run (camera EXIF, identical frames, size changes); the 30-day "same picture"
     * check does not, because a fixed camera, background and spot make a regular's daily selfies look alike.
     */
    private function kioskFace(Request $request, FaceProfile $profile, \App\Services\Face\FaceMatchResult $match): array
    {
        $dir = 'face/selfies/'.now()->format('Y/m');
        $sanitizer = app(ImageSanitizer::class);
        $selfie = $request->file('selfie');
        $extra = array_slice((array) $request->file('frames', []), 0, (int) config('attendance.liveness.burst_max_frames') - 1);
        $burst = array_merge([$selfie->getRealPath()], array_map(fn ($f) => $f->getRealPath(), $extra));

        return array_merge($this->faceNotRun(), [
            'result' => 'face_verified',
            'checked' => true,
            'profile_id' => $profile->id,
            'path' => $sanitizer->store($selfie, $dir),
            'frame_paths' => array_map(fn ($f) => $sanitizer->store($f, $dir), $extra),
            'burst' => $burst,
            'score' => round($match->score, 4),
            'face_count' => $match->faceCount,
            'quality' => round($match->quality, 4),
            'model_version' => $match->modelVersion,
            'phash' => $this->replayGuard->dhash($burst[0]),
            'replay' => $this->replayGuard->burstProblem($burst),
        ]);
    }
}
