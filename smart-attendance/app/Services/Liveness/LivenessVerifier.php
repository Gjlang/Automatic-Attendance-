<?php

namespace App\Services\Liveness;

/**
 * Anti-spoofing: is a live person in front of the camera (not a printed photo, a screen or a replayed video)?
 * Separate from face matching on purpose: a face model happily matches a photo of the right person.
 * Driver: config attendance.liveness.driver = fake | http | managed.
 */
interface LivenessVerifier
{
    /**
     * @param  string  $imagePath  first frame of the burst
     * @param  array{frames?: list<string>, challenge?: string}  $context  all burst frame paths (incl. the first) and the
     *                                                                    server-issued challenge (none | blink | turn_head)
     *
     * @throws LivenessServiceUnavailable
     */
    public function check(string $imagePath, array $context = []): LivenessResult;
}
