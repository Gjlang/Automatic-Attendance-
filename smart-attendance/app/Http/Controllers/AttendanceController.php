<?php

namespace App\Http\Controllers;

use App\Models\AttendanceAttempt;
use App\Models\Setting;
use App\Models\User;
use App\Services\AttendanceService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cookie;

class AttendanceController extends Controller
{
    public function show(Request $request, AttendanceService $service)
    {
        $user = $this->employee($request);
        if ($redirect = $this->needsFaceRegistration($user)) {
            return $redirect;
        }

        $state = $service->state($user);

        return view('attendance.show', [
            'state' => $state,
            'faceRequired' => $service->faceRequired($state['mode'] === 'checkin' ? 'in' : 'out'),
            'nonce' => $service->issueNonce(),
            'challenge' => $service->currentChallenge(), // after issueNonce: the challenge belongs to this nonce
            'retake' => $service->pendingRetake($user),
            'livenessRequired' => $service->livenessRequired($state['mode'] === 'checkin' ? 'in' : 'out', $state['day'] ?? null),
            'gpsMaxAccuracy' => Setting::get('gps_max_accuracy_m'), // UI hint only; the server decides
            'gpsMaxAttempts' => Setting::get('gps_max_attempts'),
            'shift' => $service->currentShift($user),
            'graceMinutes' => (int) ($user->schedule(today())?->grace_minutes ?? 0),
            'perfTiming' => (bool) Setting::get('perf_timing_enabled'),
        ]);
    }

    public function store(Request $request, AttendanceService $service)
    {
        $user = $this->employee($request);
        if ($redirect = $this->needsFaceRegistration($user)) {
            return $redirect;
        }

        $request->validate([
            'selfie' => ['nullable', 'image', 'mimes:jpeg,png,webp', 'max:'.config('attendance.face.max_upload_kb')],
            'camera_error' => ['nullable', 'in:denied,unavailable,not_supported'],
            'frames' => ['nullable', 'array', 'max:'.(config('attendance.liveness.burst_max_frames') - 1)],
            'frames.*' => ['image', 'mimes:jpeg,png,webp', 'max:'.config('attendance.face.max_upload_kb')],
            'nonce' => ['required', 'string'],
            'action' => ['nullable', 'in:scan,update'],
            'confirm' => ['nullable', 'boolean'],
            'device_time' => ['nullable', 'string', 'max:64'],
            'gps_readings' => ['nullable', 'string', 'max:4000'],
            'gps_error' => ['nullable', 'in:denied,unavailable,timeout'],
            // Face code from the phone (browser face driver); its shape is checked again in BrowserFaceVerifier.
            'face_descriptor' => ['nullable', 'string', 'max:6000'],
            'face_count' => ['nullable', 'integer', 'between:0,20'],
            'face_score' => ['nullable', 'numeric', 'between:0,1'],
            // Page timings (only sent when perf_timing_enabled is on); whitelisted numbers are kept, see PerfTimer.
            'client_timing' => ['nullable', 'string', 'max:500'],
        ]);

        // Readings arrive as JSON from the browser. Only lat/lng/accuracy/mocked are kept;
        // anything else (for example a "distance" the browser computed) is dropped and never trusted.
        $readings = json_decode((string) $request->input('gps_readings', '[]'), true);
        $readings = validator(['readings' => is_array($readings) ? $readings : []], [
            'readings' => ['array', 'max:'.config('attendance.gps.max_readings')],
            'readings.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'readings.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'readings.*.accuracy' => ['required', 'numeric', 'min:0', 'max:100000'],
            'readings.*.mocked' => ['nullable', 'boolean'],
        ])->validate()['readings'];
        $request->attributes->set('gps_readings', array_map(fn ($r) => [
            'lat' => (float) $r['lat'], 'lng' => (float) $r['lng'], 'accuracy' => (float) $r['accuracy'], 'mocked' => (bool) ($r['mocked'] ?? false),
        ], $readings));

        $result = $service->submit($user, $request);

        if ($result['device_token']) {
            Cookie::queue(cookie(
                config('attendance.device_cookie'),
                $result['device_token'],
                config('attendance.device_cookie_minutes'),
                '/',
                null,
                null,   // secure: follows the request scheme
                true,   // httpOnly
                false,
                'lax'
            ));
        }

        $response = redirect()->route('attendance.show')->with('attendance_flash', [
            'kind' => $result['kind'],
            'message' => $result['message'],
            // The page polls this attempt while the face check is retried in the background.
            'verify_attempt' => ! empty($result['verifying']) ? $result['attempt_id'] : null,
        ]);

        // Durations only (perf_timing_enabled): visible in DevTools > Network > the POST > Timing.
        return empty($result['timing']) ? $response : $response->header('Server-Timing', $result['timing']);
    }

    /** Polled by the "Verifying..." screen. Only the owner of the attempt can read it. */
    public function attemptStatus(Request $request, AttendanceAttempt $attempt, AttendanceService $service)
    {
        abort_unless($attempt->user_id === $request->user()->id, 404);

        return response()->json($service->attemptStatus($attempt));
    }

    public function toggleBreak(Request $request, AttendanceService $service)
    {
        $user = $this->employee($request);
        $request->validate(['nonce' => ['required', 'string'], 'break' => ['required', 'in:start,end']]);

        $result = $service->toggleBreak($user, $request);

        return redirect()->route('attendance.show')->with('attendance_flash', [
            'kind' => $result['kind'],
            'message' => $result['message'],
        ]);
    }

    /** The employee's own history. There is no user parameter, so nobody can look at someone else's. */
    public function mine(Request $request, AttendanceService $service)
    {
        $user = $this->employee($request);
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);
        $month = $request->query('month') ? Carbon::createFromFormat('Y-m-d', $request->query('month').'-01') : today();

        $month = $month->startOfMonth();
        $appeals = ['appealable' => collect(), 'pendingDates' => []];
        if (Setting::get('appeals_enabled')) { // off by default: the page is unchanged
            $appeals = [
                'appealable' => app(\App\Services\CorrectionService::class)
                    ->appealable($user, $month->copy(), $month->copy()->endOfMonth())
                    ->groupBy(fn ($r) => $r->day->work_date->toDateString()),
                'pendingDates' => \App\Models\CorrectionRequest::where('user_id', $user->id)->where('status', 'pending')
                    ->whereBetween('work_date', [$month->toDateString(), $month->copy()->endOfMonth()->toDateString().' 23:59:59'])
                    ->get()->map(fn ($c) => $c->work_date->toDateString())->all(),
            ];
        }

        return view('attendance.mine', ['month' => $month] + $appeals + $service->monthSummary($user, $month));
    }

    /** Employees cannot scan until HR / Super Admin has registered their face (Admin > Employees). */
    protected function needsFaceRegistration(User $user): ?Response
    {
        if (! app(AttendanceService::class)->faceRequired('in') || $user->activeFaceProfile()) {
            return null;
        }

        return response()->view('attendance.no-face', [], 403);
    }

    protected function employee(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->isActive() && $user->can('use-attendance'), 403, 'Your account cannot use attendance.');

        return $user;
    }
}
