<?php

namespace App\Services\Face;

final class FaceEmbeddingResult
{
    /** @param list<float> $embedding */
    public function __construct(
        public readonly array $embedding,
        public readonly float $quality,
        public readonly int $faceCount,
        public readonly string $modelVersion,
    ) {}
}
