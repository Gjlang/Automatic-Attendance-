<?php

namespace App\Services\Face;

final class FaceMatchResult
{
    public function __construct(
        public readonly float $score,
        public readonly bool $matched,
        public readonly int $faceCount,
        public readonly float $quality,
        public readonly string $modelVersion,
    ) {}
}
