<?php

namespace App\Services\Liveness;

use App\Models\Setting;

/**
 * Deterministic driver for tests and local development. No real anti-spoofing happens.
 * The HEIGHT of the first frame drives the result (face scenarios use 11-14, liveness uses 21-24):
 *   21 -> spoof (score 0.10)            22 -> borderline pass (min score + half the margin)
 *   23 -> service down                  24 -> challenge not performed (only when a challenge was issued)
 *   anything else -> live (score 0.95)
 * Never use in production.
 */
class FakeLivenessVerifier implements LivenessVerifier
{
    public const MODEL = 'fake-liveness-1';

    public function check(string $imagePath, array $context = []): LivenessResult
    {
        $height = (int) (@getimagesize($imagePath)[1] ?? 0);
        $min = (float) Setting::get('liveness_min_score');
        $challenge = $context['challenge'] ?? 'none';

        [$score, $reason] = match (true) {
            $height === 21 => [0.10, 'spoof_detected'],
            $height === 22 => [round($min + (float) Setting::get('liveness_borderline_margin') / 2, 4), null],
            $height === 23 => throw new LivenessServiceUnavailable('Fake outage'),
            $height === 24 && $challenge !== 'none' => [0.30, 'challenge_failed'],
            default => [0.95, null],
        };

        return new LivenessResult($score, $score >= $min, $reason, self::MODEL, [
            'frames' => count($context['frames'] ?? [$imagePath]),
            'challenge' => $challenge,
        ]);
    }
}
