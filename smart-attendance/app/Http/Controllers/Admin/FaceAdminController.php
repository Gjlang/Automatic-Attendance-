<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AttendanceDay;
use App\Models\FaceProfile;
use App\Models\FaceVerification;
use App\Models\Setting;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\Face\BrowserFaceVerifier;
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

        $checks = FaceVerification::with('attempt.kiosk')
            ->whereHas('attempt', fn ($q) => $q->whereDate('server_time', $date))
            ->get()->groupBy(fn ($c) => $c->attempt->user_id);

        $rows = AttendanceDay::with(['user', 'checkIn', 'checkOut'])->whereDate('work_date', $date)
            ->whereIn('user_id', $checks->keys())->get()
            ->map(fn (AttendanceDay $day) => [
                'day' => $day,
                'photos' => $checks[$day->user_id]->count(),
                'mismatch' => $checks[$day->user_id]->contains('match_result', 'rejected_face_mismatch'),
                'lowest' => $checks[$day->user_id]->whereNotNull('match_score')->min('match_score'),
                'kiosk' => $checks[$day->user_id]->map(fn ($c) => $c->attempt->kiosk?->name)->filter()->unique()->implode(', '), // R27
            ])
            ->sortBy([['mismatch', 'desc'], [fn ($a, $b) => strcmp($a['day']->user->name, $b['day']->user->name)]])
            ->values();

        return view('admin.attendance.photo-list', ['rows' => $rows, 'date' => $date,
            'threshold' => (float) Setting::get('face_match_threshold'),
            'people' => User::active()->whereHas('faceProfiles', fn ($q) => $q->active())->orderBy('name')->get(['id', 'name', 'employee_id'])]);
    }

    /**
     * HR spot check: "who is this?" (all registered employees) or "is this <user_id>?". Only the face code made on the
     * admin's device is posted, never the picture. Every check is written to the access log.
     */
    public function identify(Request $request)
    {
        abort_unless($request->user()->can('view-attendance-photos'), 403);
        $data = $request->validate([
            'face_descriptor' => ['nullable', 'string', 'max:6000'],
            'face_count' => ['required', 'integer', 'between:0,20'],
            'face_score' => ['nullable', 'numeric', 'between:0,1'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $faces = new BrowserFaceVerifier; // reads the posted face code; only browser-made profiles are comparable
        $threshold = (float) Setting::get('face_match_threshold');
        if ($faces->embed('')->faceCount !== 1) {
            return response()->json(['result' => (int) $data['face_count'] > 1 ? 'several' : 'no_face']);
        }

        $scored = FaceProfile::active()->where('model_version', BrowserFaceVerifier::MODEL)
            ->whereHas('user', fn ($q) => $q->active())
            ->when($data['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->with('user:id,name,employee_id')->get()
            ->map(fn (FaceProfile $p) => ['profile' => $p, 'score' => $faces->compare($p->embedding_encrypted, '')->score])
            ->sortByDesc('score')->values();

        $best = $scored->first();
        $second = $scored->get(1);
        $result = match (true) {
            $best === null => 'nobody_registered',
            ! empty($data['user_id']) => $best['score'] >= $threshold ? 'confirmed' : 'not_confirmed',
            $best['score'] < $threshold => 'unknown',
            // Two people both pass and are nearly as alike: do not guess between them.
            $second && $second['score'] >= $threshold && $best['score'] - $second['score'] < 0.05 => 'unsure',
            default => 'match',
        };

        $named = in_array($result, ['match', 'confirmed', 'not_confirmed', 'unsure'], true) ? $best : null;
        ActivityLogger::access('face_identify', $named['profile']->user_id ?? null,
            $result.($best ? ' '.number_format($best['score'], 2) : ''));

        return response()->json([
            'result' => $result,
            'score' => $best ? round($best['score'], 2) : null,
            'threshold' => $threshold,
            'name' => $named['profile']->user->name ?? null,
            'employee_id' => $named['profile']->user->employee_id ?? null,
            'also' => $result === 'unsure' ? $second['profile']->user->name : null,
            'photo' => $named && $named['profile']->registration_photo_path
                ? URL::temporarySignedRoute('admin.face-profiles.photo', now()->addMinutes((int) config('attendance.face.photo_link_minutes')), ['profile' => $named['profile']->id])
                : null,
        ]);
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
            // Scans of this day still waiting for a decision: approve / reject right here.
            'pending' => $day->records()->where('needs_review', true)->whereNull('reviewed_at')->whereNull('superseded_at')->orderBy('server_time')->get(),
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
