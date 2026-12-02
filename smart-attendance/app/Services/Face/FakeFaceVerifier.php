<?php

namespace App\Services\Face;

use App\Models\Setting;

/**
 * Deterministic driver for tests and local development. No real face detection happens.
 *
 * The image SIZE drives the result, so tests can build any case with a tiny GD image:
 *   height 11 -> no face          height 12 -> two faces
 *   height 13 -> low quality      height 14 -> service down (FaceServiceUnavailable)
 *   any other height -> exactly one clear face (quality 0.95)
 *   width -> "who" it is: same width % 16 = same person (score 1.0), different = different person (score 0.0)
 *
 * In the browser every camera frame has the same width, so locally everyone "matches". Never use in production.
 */
class FakeFaceVerifier implements FaceVerifier
{
    public const MODEL = 'fake-1';

    public function embed(string $imagePath): FaceEmbeddingResult
    {
        [$faces, $quality, $person] = $this->read($imagePath);

        return new FaceEmbeddingResult($faces === 1 ? $this->vector($person) : [], $quality, $faces, self::MODEL);
    }

    public function compare(array $storedEmbedding, string $imagePath): FaceMatchResult
    {
        [$faces, $quality, $person] = $this->read($imagePath);
        $score = $faces === 1 ? $this->cosine($storedEmbedding, $this->vector($person)) : 0.0;

        return new FaceMatchResult($score, $faces === 1 && $score >= (float) Setting::get('face_match_threshold'), $faces, $quality, self::MODEL);
    }

    public function health(): array
    {
        return ['ok' => true, 'model_version' => self::MODEL, 'message' => 'Fake driver (no real face recognition).'];
    }

    /** @return array{0:int,1:float,2:int} face count, quality, person */
    private function read(string $path): array
    {
        $size = @getimagesize($path);
        if (! $size) {
            return [0, 0.0, 0];
        }
        [$width, $height] = $size;

        return match ($height) {
            11 => [0, 0.0, $width],
            12 => [2, 0.9, $width],
            13 => [1, 0.2, $width],
            14 => throw new FaceServiceUnavailable('Fake outage'),
            default => [1, 0.95, $width],
        };
    }

    /** @return list<float> */
    private function vector(int $person): array
    {
        $v = array_fill(0, 16, 0.0);
        $v[$person % 16] = 1.0;

        return $v;
    }

    private function cosine(array $a, array $b): float
    {
        $dot = $na = $nb = 0.0;
        foreach ($a as $i => $x) {
            $y = (float) ($b[$i] ?? 0);
            $dot += $x * $y;
            $na += $x * $x;
            $nb += $y * $y;
        }

        return $na && $nb ? max(0.0, $dot / (sqrt($na) * sqrt($nb))) : 0.0;
    }
}
