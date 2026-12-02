<?php

namespace App\Services\Face;

/**
 * Face recognition, behind a driver (config attendance.face.driver): fake | http | managed.
 * Implementations must never store the image and must throw FaceServiceUnavailable on outages,
 * so an outage becomes "pending", never "rejected".
 * Face matching does NOT detect photos or replayed video: that is liveness (Phase 5), a separate check.
 */
interface FaceVerifier
{
    /** @throws FaceServiceUnavailable */
    public function embed(string $imagePath): FaceEmbeddingResult;

    /**
     * @param  list<float>  $storedEmbedding
     *
     * @throws FaceServiceUnavailable
     */
    public function compare(array $storedEmbedding, string $imagePath): FaceMatchResult;

    /** @return array{ok: bool, model_version: ?string, message: string} */
    public function health(): array;
}
