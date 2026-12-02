<?php

namespace App\Services\Face;

use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Calls the Python service in /face-service over the internal network.
 * Every request carries X-Shared-Secret and has short timeouts. Any network error, timeout, 5xx or
 * auth failure throws FaceServiceUnavailable (-> pending, never rejected). Images are sent, never stored there.
 */
class HttpFaceVerifier implements FaceVerifier
{
    public function embed(string $imagePath): FaceEmbeddingResult
    {
        $json = $this->send('/embed', $imagePath);

        return new FaceEmbeddingResult(
            array_map('floatval', (array) ($json['embedding'] ?? [])),
            (float) ($json['quality'] ?? 0),
            (int) ($json['face_count'] ?? 0),
            (string) ($json['model_version'] ?? 'unknown'),
        );
    }

    public function compare(array $storedEmbedding, string $imagePath): FaceMatchResult
    {
        $json = $this->send('/compare', $imagePath, ['embedding' => json_encode(array_values($storedEmbedding))]);
        $faces = (int) ($json['face_count'] ?? 0);
        $score = (float) ($json['score'] ?? 0);

        // The threshold is ours (settings), not the service's.
        return new FaceMatchResult(
            $score,
            $faces === 1 && $score >= (float) Setting::get('face_match_threshold'),
            $faces,
            (float) ($json['quality'] ?? 0),
            (string) ($json['model_version'] ?? 'unknown'),
        );
    }

    public function health(): array
    {
        try {
            $response = $this->client()->get('/health');

            return $response->successful()
                ? ['ok' => true, 'model_version' => $response->json('model_version'), 'message' => 'Face service reachable.']
                : ['ok' => false, 'model_version' => null, 'message' => 'Face service answered HTTP '.$response->status().'.'];
        } catch (ConnectionException) {
            return ['ok' => false, 'model_version' => null, 'message' => 'Face service not reachable.'];
        }
    }

    private function send(string $path, string $imagePath, array $fields = []): array
    {
        try {
            $response = $this->client()
                ->attach('image', file_get_contents($imagePath), 'image.jpg')
                ->post($path, $fields);
        } catch (ConnectionException $e) {
            throw new FaceServiceUnavailable('Face service not reachable or too slow.', 0, $e);
        }

        if (! $response->successful() || ! is_array($response->json())) {
            throw new FaceServiceUnavailable($this->describe($response));
        }

        return $response->json();
    }

    private function client(): PendingRequest
    {
        $cfg = config('attendance.face.http');

        return Http::baseUrl(rtrim((string) $cfg['url'], '/'))
            ->timeout($cfg['timeout'])
            ->connectTimeout($cfg['connect_timeout'])
            ->withHeaders(['X-Shared-Secret' => (string) $cfg['secret']])
            ->acceptJson();
    }

    private function describe(Response $response): string
    {
        return in_array($response->status(), [401, 403], true)
            ? 'Face service rejected the shared secret (check FACE_SERVICE_SECRET).'
            : 'Face service error HTTP '.$response->status().'.';
    }
}
