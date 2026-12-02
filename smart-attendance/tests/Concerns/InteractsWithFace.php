<?php

namespace Tests\Concerns;

use App\Models\FaceProfile;
use App\Models\User;
use App\Services\Face\FakeFaceVerifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Face/liveness helpers for the fake drivers: image width = which person, height = scenario
 * (face: 11 no face, 12 two faces, 13 low quality, 14 face service down;
 *  liveness: 21 spoof, 22 borderline, 23 liveness service down, 24 challenge not performed).
 * Every generated image has random content, like real camera frames, so the replay guard does not flag them.
 */
trait InteractsWithFace
{
    protected function setUpFace(): void
    {
        config(['attendance.face.driver' => 'fake', 'attendance.liveness.driver' => 'fake']);
        Storage::fake(config('attendance.face.disk'));
    }

    protected function selfie(int $person = 640, int $height = 480): UploadedFile
    {
        $img = imagecreatetruecolor($person, $height);
        $cols = 8;
        $rows = max(1, min(8, $height));
        for ($x = 0; $x < $cols; $x++) {
            for ($y = 0; $y < $rows; $y++) {
                imagefilledrectangle($img, intdiv($x * $person, $cols), intdiv($y * $height, $rows),
                    intdiv(($x + 1) * $person, $cols), intdiv(($y + 1) * $height, $rows),
                    imagecolorallocate($img, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }
        ob_start();
        imagejpeg($img, null, 90);

        return UploadedFile::fake()->createWithContent('selfie.jpg', (string) ob_get_clean());
    }

    /** Extra burst frames (the selfie is frame 1). */
    protected function burst(int $count = 3, int $person = 640, int $height = 480): array
    {
        return array_map(fn () => $this->selfie($person, $height), range(1, $count));
    }

    protected function registerFace(User $user, int $person = 640): User
    {
        $image = $this->selfie($person); // keep a reference: the temp file is deleted when the object is freed
        $embedding = (new FakeFaceVerifier)->embed($image->getRealPath());

        FaceProfile::create([
            'user_id' => $user->id,
            'embedding_encrypted' => $embedding->embedding,
            'model_version' => $embedding->modelVersion,
            'quality' => $embedding->quality,
        ]);
        $user->forceFill([
            'face_registered_at' => now(),
            'consent_accepted_at' => now(),
            'consent_version' => config('attendance.face.consent_version'),
        ])->save();

        return $user;
    }
}
