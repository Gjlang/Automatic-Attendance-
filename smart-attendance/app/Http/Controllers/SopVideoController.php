<?php

namespace App\Http\Controllers;

use App\Models\SopVideo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * SOP videos, on their own page (Home > SOP videos), managed in Admin > Leave > SOP videos. Signed-in staff only:
 * the files sit on the private disk (storage/app/private/sop/), never in the web root.
 */
class SopVideoController extends Controller
{
    public function index()
    {
        return view('sop.index', ['videos' => SopVideo::playable()]);
    }

    public function show(Request $request, SopVideo $video)
    {
        // Hidden videos: HR may still preview them in Admin. A missing file is a 404, never a broken page.
        abort_unless(($video->active || $request->user()->can('manage-employees')) && $video->fileExists(), 404);

        // A real file response: phones (iOS Safari) need byte ranges (206) to play and seek a video.
        return response()->file(Storage::disk(SopVideo::DISK)->path($video->path), [
            'Content-Type' => 'video/mp4',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
