<?php

namespace App\Services\Liveness;

use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Calls POST /liveness on the Python service (same service and secret as face matching).
 * Network errors, timeouts, 5xx and auth failures throw LivenessServiceUnavailable (-> pending, never rejected).
 * The pass/fail decision is ours: setting liveness_min_score.
 */
class HttpLivenessVerifier implements LivenessVerifier
{
    public function check(string $imagePath, array $context = []): LivenessResult
    {
        $cfg = config('attendance.face.http');
        $request = Http::baseUrl(rtrim((string) $cfg['url'], '/'))
            ->timeout($cfg['timeout'])
            ->connectTimeout($cfg['connect_timeout'])
            ->withHeaders(['X-Shared-Secret' => (string) $cfg['secret']])
            ->acceptJson();

        foreach ($context['frames'] ?? [$imagePath] as $i => $frame) {
            $request = $request->attach('frames', file_get_contents($frame), "frame{$i}.jpg");
        }

        try {
            $response = $request->post('/liveness', ['challenge' => $context['challenge'] ?? 'none']);
        } catch (ConnectionException $e) {
            throw new LivenessServiceUnavailable('Liveness service not reachable or too slow.', 0, $e);
        }

        if (! $response->successful() || ! is_array($response->json())) {
            throw new LivenessServiceUnavailable('Liveness service error HTTP '.$response->status().'.');
        }

        $score = (float) $response->json('score', 0);

        return new LivenessResult(
            $score,
            $score >= (float) Setting::get('liveness_min_score'),
            $response->json('reason'),
            (string) $response->json('model_version', 'unknown'),
            (array) $response->json('signals', []),
        );
    }
}
