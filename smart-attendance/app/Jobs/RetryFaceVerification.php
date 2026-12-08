<?php

namespace App\Jobs;

use App\Models\AttendanceAttempt;
use App\Models\FaceProfile;
use App\Services\AttendanceService;
use App\Services\Face\FaceMatchResult;
use App\Services\Face\FaceServiceUnavailable;
use App\Services\Face\FaceVerifier;
use App\Services\Liveness\LivenessServiceUnavailable;
use App\Services\Liveness\LivenessVerifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

/**
 * Re-runs face match (and liveness, when the attempt needs it) for an attempt that went pending because the face or
 * liveness service was down or slow. Still down: try again later (up to attendance.face.retry_tries).
 * It never rejects because of an outage.
 */
class RetryFaceVerification implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public function __construct(public int $attemptId)
    {
        $this->tries = (int) config('attendance.face.retry_tries');
    }

    public function handle(FaceVerifier $faces, AttendanceService $attendance, LivenessVerifier $liveness): void
    {
        $attempt = AttendanceAttempt::with('user')->find($this->attemptId);
        if (! $attempt || ! in_array($attempt->final_result, ['pending_face_service_unavailable', 'pending_liveness_service_unavailable'], true)) {
            return; // already resolved (or HR decided)
        }

        $first = $attempt->faceVerifications()->oldest('id')->first();
        $profile = $first?->face_profile_id ? FaceProfile::active()->find($first->face_profile_id) : null;
        if (! $first?->selfie_path || ! $profile) {
            return; // nothing to compare: stays pending for HR
        }

        // shortcut: path() needs a local disk; for S3 download to temp files first.
        $disk = Storage::disk(config('attendance.face.disk'));
        $burst = array_map(fn ($p) => $disk->path($p), array_merge([$first->selfie_path], (array) $first->frame_paths));

        try {
            // Face already matched during the scan (only liveness was down): reuse that result. The browser driver
            // could not compare again here anyway: its face code came with the scan request, not with the stored photo.
            $match = $attempt->face_result === 'face_verified'
                ? new FaceMatchResult((float) $first->match_score, true, (int) $first->face_count, (float) $first->quality, (string) $first->model_version)
                : $faces->compare($profile->embedding_encrypted, $burst[0]);
            $live = null;
            if ($match->matched && $attempt->liveness_result !== 'not_required') {
                $live = $liveness->check($burst[0], ['frames' => $burst, 'challenge' => $attempt->flags['challenge'] ?? 'none']);
            }
        } catch (FaceServiceUnavailable|LivenessServiceUnavailable) {
            if ($this->attempts() < $this->tries) {
                $this->release((int) config('attendance.face.retry_delay_seconds'));
            }

            return;
        }

        $attendance->applyFaceRetry($attempt, $profile, $first->selfie_path, $match, $live);
    }
}
