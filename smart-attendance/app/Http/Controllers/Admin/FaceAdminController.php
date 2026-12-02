<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AttendanceDay;
use App\Models\FaceProfile;
use App\Models\FaceVerification;
use App\Models\Setting;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Face\FaceRegistrationService;
use App\Services\Face\FaceServiceUnavailable;
use App\Services\Face\FaceVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class FaceAdminController extends Controller
{
    /** HR reset: mandatory reason, old profile kept as replaced, employee registers again. */
    public function reset(Request $request, User $employee, FaceRegistrationService $service)
    {
        abort_unless($request->user()->can('manage-employees'), 403);
        abort_if($employee->hasRole('Super Admin') && ! $request->user()->hasRole('Super Admin'), 403);

        $service->reset($employee, $request->validate(['reason' => ['required', 'string', 'max:500']])['reason']);

        return back()->with('status', 'Face registration reset. Take a new face photo in this form before the next scan.');
    }

    /**
     * Attendance selfie. Needs a valid short-lived signature AND view-attendance-photos; every view is logged.
     * Links are made with URL::temporarySignedRoute (see employee edit page).
     */
    public function selfie(Request $request, FaceVerification $verification)
    {
        abort_unless($request->user()->can('view-attendance-photos'), 403);
        $disk = Storage::disk(config('attendance.face.disk'));
        abort_unless($verification->selfie_path && $disk->exists($verification->selfie_path), 404);

        ActivityLogger::access('attendance_photo', $verification->id, 'viewed');

        return response($disk->get($verification->selfie_path), 200, [
            'Content-Type' => $disk->mimeType($verification->selfie_path) ?: 'image/jpeg',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Disposition' => 'inline',
        ]);
    }

    /** Registration photo (what check-in selfies are compared with). Same protection as selfie(). */
    public function registrationPhoto(Request $request, FaceProfile $profile)
    {
        abort_unless($request->user()->can('view-attendance-photos'), 403);
        $disk = Storage::disk(config('attendance.face.disk'));
        abort_unless($profile->registration_photo_path && $disk->exists($profile->registration_photo_path), 404);

        ActivityLogger::access('registration_photo', $profile->id, 'viewed');

        return response($disk->get($profile->registration_photo_path), 200, [
            'Content-Type' => $disk->mimeType($profile->registration_photo_path) ?: 'image/jpeg',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Disposition' => 'inline',
        ]);
    }

    /** Everyone who scanned on a date, failed face checks first, each linking to compare(). */
    public function index(Request $request)
    {
        abort_unless($request->user()->can('view-attendance-photos'), 403);
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? today()->toDateString();

        $checks = FaceVerification::with('attempt')
            ->whereHas('attempt', fn ($q) => $q->whereDate('server_time', $date))
            ->get()->groupBy(fn ($c) => $c->attempt->user_id);

        $rows = AttendanceDay::with(['user', 'checkIn', 'checkOut'])->whereDate('work_date', $date)
            ->whereIn('user_id', $checks->keys())->get()
            ->map(fn (AttendanceDay $day) => [
                'day' => $day,
                'photos' => $checks[$day->user_id]->count(),
                'mismatch' => $checks[$day->user_id]->contains('match_result', 'rejected_face_mismatch'),
                'lowest' => $checks[$day->user_id]->whereNotNull('match_score')->min('match_score'),
            ])
            ->sortBy([['mismatch', 'desc'], [fn ($a, $b) => strcmp($a['day']->user->name, $b['day']->user->name)]])
            ->values();

        return view('admin.attendance.photo-list', ['rows' => $rows, 'date' => $date,
            'threshold' => (float) Setting::get('face_match_threshold')]);
    }

    /** Every selfie of one employee-day next to the registered photo it was compared with, so HR can see who scanned. */
    public function compare(Request $request, AttendanceDay $day)
    {
        abort_unless($request->user()->can('view-attendance-photos'), 403);
        $day->load('user');

        // shortcut: matched by calendar date, so a night shift's scans after midnight show on the next date's page.
        $checks = FaceVerification::with('attempt')
            ->whereHas('attempt', fn ($q) => $q->where('user_id', $day->user_id)->whereDate('server_time', $day->work_date))
            ->orderBy('id')->get();
        $current = $day->user->activeFaceProfile();
        $profiles = FaceProfile::whereIn('id', $checks->pluck('face_profile_id')->filter()->unique())->get()->keyBy('id');

        $minutes = (int) config('attendance.face.photo_link_minutes');
        $signed = fn (string $route, array $params) => URL::temporarySignedRoute($route, now()->addMinutes($minutes), $params);

        ActivityLogger::access('photo_comparison', $day->id, 'viewed');

        return view('admin.attendance.photos', [
            'day' => $day,
            'threshold' => (float) Setting::get('face_match_threshold'),
            'rows' => $checks->map(function (FaceVerification $check) use ($profiles, $current, $signed) {
                $profile = $profiles->get($check->face_profile_id) ?? $current; // the photo it was compared with

                return [
                    'check' => $check,
                    'selfie' => $check->selfie_path ? $signed('admin.face-photos.show', ['verification' => $check->id]) : null,
                    'registered' => $profile?->registration_photo_path ? $signed('admin.face-profiles.photo', ['profile' => $profile->id]) : null,
                    'replaced' => $profile && $profile->replaced_at !== null,
                ];
            }),
        ]);
    }

    /** Super Admin test tool: shows what the face service sees in an image. Never shows the embedding. */
    public function testForm(Request $request, FaceVerifier $faces)
    {
        abort_unless($request->user()->can('view-face-data'), 403);

        return view('admin.face-test', ['health' => $faces->health(), 'result' => null]);
    }

    public function test(Request $request, FaceVerifier $faces)
    {
        abort_unless($request->user()->can('view-face-data'), 403);
        $request->validate(['image' => ['required', 'image', 'max:'.config('attendance.face.max_upload_kb')]]);

        try {
            $embedding = $faces->embed($request->file('image')->getRealPath());
            $result = [
                'face_count' => $embedding->faceCount,
                'quality' => round($embedding->quality, 3),
                'model_version' => $embedding->modelVersion,
                'embedding_length' => count($embedding->embedding),
            ];
        } catch (FaceServiceUnavailable $e) {
            $result = ['error' => $e->getMessage()];
        }

        ActivityLogger::access('face_test_tool', null, 'used'); // the uploaded image is not stored

        return view('admin.face-test', ['health' => $faces->health(), 'result' => $result]);
    }
}
