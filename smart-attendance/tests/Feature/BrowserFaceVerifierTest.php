<?php

namespace Tests\Feature;

use App\Services\Face\BrowserFaceVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrowserFaceVerifierTest extends TestCase
{
    use RefreshDatabase; // the match threshold is a setting

    private function phoneSends(array $descriptor, int $count = 1, float $score = 0.9): void
    {
        request()->merge(['face_descriptor' => json_encode($descriptor), 'face_count' => $count, 'face_score' => $score]);
    }

    private function code(float $value, int $at = 0): array
    {
        $v = array_fill(0, 128, 0.0);
        $v[$at] = $value;

        return $v;
    }

    public function test_same_face_code_matches_and_a_distant_one_does_not(): void
    {
        $faces = new BrowserFaceVerifier;
        $stored = $this->code(0.3);

        $this->phoneSends($this->code(0.35)); // distance 0.05
        $same = $faces->compare($stored, 'ignored.jpg');
        $this->assertTrue($same->matched);
        $this->assertEqualsWithDelta(0.95, $same->score, 0.001);

        $this->phoneSends($this->code(0.6, 5)); // distance ~0.67
        $this->assertFalse($faces->compare($stored, 'ignored.jpg')->matched);
    }

    public function test_bad_or_missing_face_codes_count_as_no_face(): void
    {
        $faces = new BrowserFaceVerifier;

        foreach ([[0.1, 0.2], array_fill(0, 128, 'x'), array_fill(0, 128, 5.0)] as $bad) {
            $this->phoneSends($bad);
            $this->assertSame(0, $faces->embed('ignored.jpg')->faceCount);
            $this->assertSame([], $faces->embed('ignored.jpg')->embedding);
        }

        $this->phoneSends([], 2); // two faces seen on the phone
        $this->assertSame(2, $faces->embed('ignored.jpg')->faceCount);

        request()->replace([]);
        $this->assertFalse($faces->compare($this->code(0.3), 'ignored.jpg')->matched);
    }
}
