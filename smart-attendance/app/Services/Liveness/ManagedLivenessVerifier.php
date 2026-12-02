<?php

namespace App\Services\Liveness;

/**
 * STUB for a managed liveness provider. Not implemented: every call reports "unavailable" (-> pending, never rejected).
 *
 * AWS Rekognition Face Liveness does not take uploaded frames. It needs its own flow:
 *   1. server: CreateFaceLivenessSession -> SessionId (store it on the attempt, it replaces our nonce-bound challenge)
 *   2. browser: the AWS Amplify FaceLivenessDetector component streams video to AWS for that SessionId
 *   3. server: GetFaceLivenessSessionResults(SessionId) -> Confidence (0-100) and a reference image
 * Implement check() by reading $context['session_id'] and returning Confidence / 100 as the score.
 * Check PDPA cross-border transfer rules and AWS region before sending employee video abroad.
 */
class ManagedLivenessVerifier implements LivenessVerifier
{
    public function check(string $imagePath, array $context = []): LivenessResult
    {
        throw new LivenessServiceUnavailable('Managed liveness provider is not implemented.');
    }
}
