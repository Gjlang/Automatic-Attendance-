<?php

namespace App\Support;

/**
 * Checks an uploaded SOP video by its content, not its name: an MP4 (ftyp box first) whose video is H.264 (avc1)
 * and whose sound, if any, is AAC (mp4a). Reads only the top-level box headers and the moov box (a few MB at most),
 * so a 500 MB file is checked in well under a second.
 */
class Mp4Check
{
    /** @return array{ok: bool, error: ?string, plays_on_iphone: bool, note: string} */
    public static function inspect(string $path): array
    {
        $fail = fn (string $e) => ['ok' => false, 'error' => $e, 'plays_on_iphone' => false, 'note' => ''];
        $f = @fopen($path, 'rb');
        if (! $f) {
            return $fail('The file could not be read.');
        }
        $size = filesize($path);
        $boxes = [];
        $moov = null;
        $pos = 0;
        try {
            while ($pos + 8 <= $size && count($boxes) < 200) {
                fseek($f, $pos);
                $head = fread($f, 16);
                if (strlen($head) < 8) {
                    break;
                }
                $len = unpack('N', substr($head, 0, 4))[1];
                $type = substr($head, 4, 4);
                $headLen = 8;
                if ($len === 1 && strlen($head) === 16) {           // 64-bit size
                    $len = unpack('J', substr($head, 8, 8))[1];
                    $headLen = 16;
                } elseif ($len === 0) {                               // to the end of the file
                    $len = $size - $pos;
                }
                if ($len < $headLen || ! preg_match('/^[\x20-\x7e]{4}$/', $type)) {
                    break;
                }
                $boxes[] = $type;
                if ($type === 'moov' && $len <= 64 * 1024 * 1024) {
                    fseek($f, $pos + $headLen);
                    $moov = fread($f, $len - $headLen);
                }
                $pos += $len;
            }
        } finally {
            fclose($f);
        }

        if (($boxes[0] ?? null) !== 'ftyp') {
            return $fail('This is not an MP4 video (export it from your phone or editor as MP4, H.264).');
        }
        if ($moov === null) {
            return $fail('The MP4 has no index (moov box): the file is incomplete or damaged. Upload it again.');
        }
        $h264 = str_contains($moov, 'avc1') || str_contains($moov, 'avc3');
        $hevc = str_contains($moov, 'hvc1') || str_contains($moov, 'hev1');
        if (! $h264) {
            return $fail($hevc
                ? 'The video is HEVC (H.265, the iPhone "High Efficiency" format), which most Android phones and Windows browsers cannot play. Export it as H.264 ("Most Compatible") and upload again.'
                : 'The video is not H.264. Export it as MP4 with H.264 video and AAC sound, then upload again.');
        }
        $hasSound = str_contains($moov, 'soun');
        $aac = str_contains($moov, 'mp4a');
        $notes = [];
        if ($hasSound && ! $aac) {
            $notes[] = 'The sound is not AAC: iPhones may play the video without sound.';
        }
        if (array_search('moov', $boxes, true) > array_search('mdat', $boxes, true) && in_array('mdat', $boxes, true)) {
            $notes[] = 'The index is at the end of the file ("not fast start"): it plays, but phones wait a little before it starts.';
        }

        return ['ok' => true, 'error' => null, 'plays_on_iphone' => ! $hasSound || $aac,
            'note' => $notes ? implode(' ', $notes) : 'MP4, H.264'.($aac ? ' + AAC' : ', no sound').': plays on iPhone, Android and computers.'];
    }
}
