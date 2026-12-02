<?php

namespace App\Services\Face;

use App\Models\FaceProfile;
use App\Models\Setting;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FaceRegistrationService
{
    public function __construct(private FaceVerifier $faces) {}

    public function acceptConsent(User $user): void
    {
        $user->forceFill([
            'consent_accepted_at' => now(),
            'consent_version' => config('attendance.face.consent_version'),
        ])->save();

        ActivityLogger::audit('face.consent_accepted', $user, null, ['consent_version' => $user->consent_version]);
    }

    /**
     * Registers from several frames: every frame must show exactly one face; the best quality frame is kept.
     *
     * @param  list<UploadedFile>  $frames
     */
    public function register(User $user, array $frames): FaceProfile
    {
        if (! $user->hasCurrentConsent()) {
            throw ValidationException::withMessages(['frames' => 'Please read and accept the privacy notice first.']);
        }
        if ($user->activeFaceProfile()) {
            throw ValidationException::withMessages(['frames' => 'Your face is already registered. Ask HR if it needs to be redone.']);
        }

        $minQuality = (float) Setting::get('face_min_quality');
        $results = [];
        foreach ($frames as $frame) {
            try {
                $results[] = [$frame, $this->faces->embed($frame->getRealPath())];
            } catch (FaceServiceUnavailable) {
                throw ValidationException::withMessages(['frames' => 'Face check is not available right now. Please try again in a few minutes.']);
            }
        }

        $good = array_filter($results, fn ($r) => $r[1]->faceCount === 1 && $r[1]->quality >= $minQuality && $r[1]->embedding !== []);
        if ($good === []) {
            throw ValidationException::withMessages(['frames' => $this->explain(array_column($results, 1))]);
        }
        usort($good, fn ($a, $b) => $b[1]->quality <=> $a[1]->quality);
        [$bestFrame, $best] = $good[0];

        return DB::transaction(function () use ($user, $bestFrame, $best) {
            $profile = FaceProfile::create([
                'user_id' => $user->id,
                'embedding_encrypted' => $best->embedding,
                'model_version' => $best->modelVersion,
                'registration_photo_path' => app(\App\Services\ImageSanitizer::class)->store($bestFrame, 'face/registrations'),
                'quality' => $best->quality,
                'registered_by' => auth()->id(),
            ]);
            $user->forceFill(['face_registered_at' => now()])->save();

            // Never put the embedding in the audit log.
            ActivityLogger::audit('face.registered', $user, null, [
                'face_profile_id' => $profile->id, 'model_version' => $profile->model_version, 'quality' => $profile->quality,
            ]);

            return $profile;
        });
    }

    /** HR reset: the old profile is kept as "replaced" (never overwritten) and the employee registers again. */
    public function reset(User $employee, string $reason): void
    {
        DB::transaction(function () use ($employee, $reason) {
            $profile = $employee->activeFaceProfile();
            $profile?->update(['replaced_at' => now(), 'replaced_reason' => $reason]);
            $employee->forceFill(['face_registered_at' => null])->save();

            ActivityLogger::audit('face.registration_reset', $employee,
                ['face_profile_id' => $profile?->id], ['face_registered_at' => null], $reason);
        });
    }

    /** @param list<FaceEmbeddingResult> $results */
    private function explain(array $results): string
    {
        return match (true) {
            collect($results)->every(fn ($r) => $r->faceCount === 0) => 'No face was found. Face the camera in good light.',
            collect($results)->contains(fn ($r) => $r->faceCount > 1) => 'More than one face was seen. Make sure only you are in the picture.',
            default => 'The picture is not clear enough. Move to brighter light and hold the phone still.',
        };
    }
}
