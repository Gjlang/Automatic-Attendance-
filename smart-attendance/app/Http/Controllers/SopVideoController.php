<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Storage;

/**
 * SOP videos, on their own page (Home > SOP videos). Signed-in staff only: the files sit on the private disk
 * (storage/app/private/sop/, uploaded by hand), never in the web root.
 */
class SopVideoController extends Controller
{
    /** File name => title. Add a video: upload the file to storage/app/private/sop/ and list it here. */
    public const VIDEOS = [
        'sop-1.mp4' => 'SOP video 1',
        'sop-2.mp4' => 'SOP video 2',
    ];

    /** The videos whose file is really on the server (a missing upload is simply not shown). */
    public static function available(): array
    {
        return array_filter(self::VIDEOS, fn ($file) => Storage::disk('local')->exists('sop/'.$file), ARRAY_FILTER_USE_KEY);
    }

    public function index()
    {
        return view('sop.index', ['videos' => self::available()]);
    }

    public function show(string $file)
    {
        abort_unless(isset(self::available()[$file]), 404);

        // A real file response: phones (iOS Safari) need byte ranges to play and seek a video.
        return response()->file(Storage::disk('local')->path('sop/'.$file), [
            'Content-Type' => 'video/mp4',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
