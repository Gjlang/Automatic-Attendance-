<?php

namespace App\Http\Controllers;

use App\Services\KioskAttendanceService;
use Illuminate\Http\Request;

/**
 * R27 kiosk check-in pages (/kiosk). No login: the KioskDevice middleware lets only a paired device in. Everything
 * is decided on the server (KioskAttendanceService); the page only shows the answers.
 */
class KioskController extends Controller
{
    public function show(Request $request)
    {
        return response()->view('kiosk.show', ['kiosk' => $request->attributes->get('kiosk')])
            ->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function identify(Request $request, KioskAttendanceService $service)
    {
        $request->validate([
            'face_descriptor' => ['nullable', 'string', 'max:6000'],
            'face_count' => ['required', 'integer', 'between:0,20'],
            'face_score' => ['nullable', 'numeric', 'between:0,1'],
        ]);

        return response()->json($service->identify($request->attributes->get('kiosk'), $request))->header('Cache-Control', 'no-store');
    }

    public function confirm(Request $request, KioskAttendanceService $service)
    {
        $request->validate([
            'nonce' => ['required', 'string'],
            'selfie' => ['required', 'image', 'mimes:jpeg,png,webp', 'max:'.config('attendance.face.max_upload_kb')],
            'frames' => ['nullable', 'array', 'max:'.(config('attendance.liveness.burst_max_frames') - 1)],
            'frames.*' => ['image', 'mimes:jpeg,png,webp', 'max:'.config('attendance.face.max_upload_kb')],
            'device_time' => ['nullable', 'string', 'max:64'],
            'face_descriptor' => ['nullable', 'string', 'max:6000'],
            'face_count' => ['required', 'integer', 'between:0,20'],
            'face_score' => ['nullable', 'numeric', 'between:0,1'],
        ]);

        return response()->json($service->confirm($request->attributes->get('kiosk'), $request))->header('Cache-Control', 'no-store');
    }
}
