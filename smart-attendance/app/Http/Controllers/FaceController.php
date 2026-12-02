<?php

namespace App\Http\Controllers;

use App\Services\Face\FaceRegistrationService;
use Illuminate\Http\Request;

/** One-time privacy notice + face registration by the employee. */
class FaceController extends Controller
{
    public function consent(Request $request)
    {
        $this->allow($request);

        return view('face.consent', [
            'version' => config('attendance.face.consent_version'),
            'accepted' => $request->user()->hasCurrentConsent(),
        ]);
    }

    public function acceptConsent(Request $request, FaceRegistrationService $service)
    {
        $this->allow($request);
        $request->validate(['read_notice' => ['accepted']], ['read_notice.accepted' => 'Please confirm you have read the notice.']);

        if (! $request->user()->hasCurrentConsent()) {
            $service->acceptConsent($request->user());
        }

        return redirect()->route('face.register');
    }

    public function create(Request $request)
    {
        $this->allow($request);
        $user = $request->user();

        if (! $user->hasCurrentConsent()) {
            return redirect()->route('face.consent');
        }
        if ($user->activeFaceProfile()) {
            return redirect()->route('attendance.show')->with('attendance_flash', ['kind' => 'info', 'message' => 'Your face is already registered.']);
        }

        return view('face.register');
    }

    public function store(Request $request, FaceRegistrationService $service)
    {
        $this->allow($request);
        $request->validate([
            'frames' => ['required', 'array', 'min:1', 'max:3'],
            'frames.*' => ['image', 'mimes:jpeg,png,webp', 'max:'.config('attendance.face.max_upload_kb')],
        ], ['frames.required' => 'No picture was taken. Allow the camera and try again.']);

        $service->register($request->user(), $request->file('frames'));

        return redirect()->route('attendance.show')->with('attendance_flash', [
            'kind' => 'success', 'message' => 'Face registered. You can now check in.',
        ]);
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user()->can('use-attendance'), 403);
    }
}
