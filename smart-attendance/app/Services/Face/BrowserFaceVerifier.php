<?php

namespace App\Services\Face;

use App\Models\Setting;

/**
 * Face recognition without a server-side model (works on cPanel / shared hosting).
 *
 * The phone runs face-api (resources/js/face-camera.js) on the selfie and posts the face code with it:
 * face_descriptor (128 numbers), face_count, face_score. This class validates that input and compares codes here,
 * so the browser never decides "match". Score = 1 - euclidean distance (same person usually 0.5-0.8,
 * different people below 0.4); match when score >= face_match_threshold.
 *
 * The image path is not read: the code belongs to the photo it was posted with.
 * shortcut: a tampered browser could post another face code, but it would need the victim's face to make one
 * (same risk as holding up their photo). Use the http driver (face-service) on a VPS for server-side checking.
 */
class BrowserFaceVerifier implements FaceVerifier
{
    public const MODEL = 'face-api-128';

    public function embed(string $imagePath): FaceEmbeddingResult
    {
        [$descriptor, $count, $quality] = $this->posted();

        return new FaceEmbeddingResult($descriptor, $quality, $count, self::MODEL);
    }

    public function compare(array $storedEmbedding, string $imagePath): FaceMatchResult
    {
        [$descriptor, $count, $quality] = $this->posted();
        $score = 0.0;
        if ($descriptor !== [] && count($storedEmbedding) === 128) {
            $sum = 0.0;
            foreach ($descriptor as $i => $v) {
                $sum += ($v - (float) $storedEmbedding[$i]) ** 2;
            }
            $score = max(0.0, 1 - sqrt($sum));
        }

        return new FaceMatchResult(round($score, 4), $descriptor !== [] && $score >= (float) Setting::get('face_match_threshold'),
            $count, $quality, self::MODEL);
    }

    public function health(): array
    {
        return ['ok' => true, 'model_version' => self::MODEL, 'message' => 'Face code made in the browser, compared on the server.'];
    }

    /** @return array{0: list<float>, 1: int, 2: float} descriptor (empty unless valid and exactly one face), face count, quality */
    private function posted(): array
    {
        $count = max(0, min(20, (int) request()->input('face_count', 0)));
        $quality = max(0.0, min(1.0, (float) request()->input('face_score', 0)));
        $descriptor = json_decode((string) request()->input('face_descriptor', ''), true);

        $valid = $count === 1 && is_array($descriptor) && array_is_list($descriptor) && count($descriptor) === 128
            && collect($descriptor)->every(fn ($v) => is_int($v) || is_float($v) ? abs($v) < 2 : false);

        return [$valid ? array_map('floatval', $descriptor) : [], $valid ? 1 : ($count === 1 ? 0 : $count), $valid ? $quality : 0.0];
    }
}
