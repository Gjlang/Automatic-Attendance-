<?php

namespace App\Services\Liveness;

use App\Models\FaceVerification;
use App\Models\Setting;
use App\Models\User;

/**
 * Server-side anti-replay checks on the uploaded burst, run before the liveness model and needing no service:
 *   - exif_present:        the attendance page captures from a <canvas>. Camera EXIF (maker, model, capture time, GPS)
 *                          means a photo file was injected instead of a live capture. Safari on iPhone writes a small
 *                          technical EXIF block (colour space, size) into canvas JPEGs: that is allowed.
 *   - inconsistent_frames: frames of one burst have different sizes.
 *   - identical_frames:    two frames of the burst are byte-identical (a still image fed in, not a camera).
 *   - duplicate_image:     the selfie's perceptual hash is (almost) the same as one of this employee's selfies from the
 *                          last liveness_duplicate_days days (a re-used picture).
 * The selfie's own nonce is checked earlier (AttendanceService::nonceValid), so a captured upload cannot be resent.
 */
class ReplayGuard
{
    /**
     * @param  list<string>  $paths  burst frames, first one is the selfie
     * @return array{phash: ?string, reason: ?string}
     */
    public function check(User $user, array $paths): array
    {
        $phash = $this->dhash($paths[0]);

        if ($problem = $this->burstProblem($paths)) {
            return ['phash' => $phash, 'reason' => $problem];
        }

        if ($phash !== null && $this->seenBefore($user, $phash)) {
            return ['phash' => $phash, 'reason' => 'duplicate_image'];
        }

        return ['phash' => $phash, 'reason' => null];
    }

    /** Checks on the burst itself (no history): exif_present | inconsistent_frames | identical_frames | null. */
    public function burstProblem(array $paths): ?string
    {
        foreach ($paths as $path) {
            if ($this->hasExif($path)) {
                return 'exif_present';
            }
        }

        if (count(array_unique(array_map(fn ($p) => implode('x', array_slice((array) @getimagesize($p), 0, 2)), $paths))) > 1) {
            return 'inconsistent_frames';
        }

        $hashes = array_map('md5_file', $paths);

        return count($hashes) > 1 && count(array_unique($hashes)) < count($hashes) ? 'identical_frames' : null;
    }

    /** 64-bit difference hash, as 16 hex characters. Survives re-compression and small resizes. */
    public function dhash(string $path): ?string
    {
        $data = @file_get_contents($path);
        $img = $data ? @imagecreatefromstring($data) : false;
        if (! $img) {
            return null;
        }

        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $img, 0, 0, 0, 0, 9, 8, imagesx($img), imagesy($img));
        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= $this->gray($small, $x, $y) > $this->gray($small, $x + 1, $y) ? '1' : '0';
            }
        }

        return str_pad(implode('', array_map(fn ($nibble) => dechex(bindec($nibble)), str_split($bits, 4))), 16, '0', STR_PAD_LEFT);
    }

    public static function hamming(string $a, string $b): int
    {
        $distance = 0;
        for ($i = 0; $i < 16; $i++) {
            $distance += substr_count(decbin(hexdec($a[$i]) ^ hexdec($b[$i])), '1');
        }

        return $distance;
    }

    private function seenBefore(User $user, string $phash): bool
    {
        $max = (int) config('attendance.liveness.duplicate_hamming_distance');

        return FaceVerification::query()
            ->whereNotNull('phash')
            ->where('created_at', '>=', now()->subDays((int) Setting::get('liveness_duplicate_days')))
            ->whereHas('attempt', fn ($q) => $q->where('user_id', $user->id))
            ->pluck('phash')
            ->unique()
            ->contains(fn ($old) => self::hamming($old, $phash) <= $max);
    }

    /** EXIF that only a camera / photo file has: maker, model, capture time or GPS. */
    private function hasExif(string $path): bool
    {
        $head = (string) @file_get_contents($path, false, null, 0, 65536);
        if (! (str_starts_with($head, "\xFF\xD8") && str_contains($head, "Exif\x00\x00"))) {
            return false;
        }
        // shortcut: without PHP's exif extension the check is skipped (it cannot tell Safari's EXIF from a camera's);
        // enable "exif" in cPanel > Select PHP Version.
        if (! function_exists('exif_read_data')) {
            return false;
        }
        $exif = @exif_read_data($path);

        return is_array($exif) && collect(['Make', 'Model', 'DateTimeOriginal', 'DateTimeDigitized', 'GPSLatitude'])
            ->contains(fn ($tag) => isset($exif[$tag]));
    }

    private function gray(\GdImage $img, int $x, int $y): float
    {
        $rgb = imagecolorat($img, $x, $y);

        return 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
    }
}
