<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores an uploaded photo safely:
 *  - dimensions are read from the header first and huge images are refused before decoding (decompression bombs);
 *  - the image is decoded with GD and re-encoded as JPEG, which drops EXIF / GPS / maker metadata and any payload
 *    hidden after the image data;
 *  - the file gets a random name on the private disk.
 * The original upload is still available to the caller (e.g. ReplayGuard looks for EXIF before this runs).
 */
class ImageSanitizer
{
    public function store(UploadedFile $file, string $dir): string
    {
        $size = @getimagesize($file->getRealPath());
        if (! $size || $size[0] * $size[1] > (int) config('attendance.security.max_image_pixels')) {
            throw ValidationException::withMessages(['selfie' => 'The picture is too large or not a valid image.']);
        }

        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if (! $image) {
            throw ValidationException::withMessages(['selfie' => 'The picture could not be read.']);
        }

        ob_start();
        imagejpeg($image, null, 90);
        $path = trim($dir, '/').'/'.Str::random(40).'.jpg';
        Storage::disk(config('attendance.face.disk'))->put($path, (string) ob_get_clean());

        return $path;
    }
}
