<?php

namespace App\Services\Liveness;

final class LivenessResult
{
    public function __construct(
        public readonly float $score,
        public readonly bool $passed,
        public readonly ?string $reason,
        public readonly string $modelVersion,
        public readonly array $signals = [],
    ) {}
}
