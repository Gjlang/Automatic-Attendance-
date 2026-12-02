<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LivenessLabTest;
use App\Models\Setting;
use App\Services\ActivityLogger;
use App\Services\Liveness\LivenessServiceUnavailable;
use App\Services\Liveness\LivenessVerifier;
use App\Services\Liveness\ReplayGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Liveness test lab (Super Admin): try a live face, a printed photo, a phone screen or a video and compare scores
 * before go-live. Every result is logged in liveness_lab_tests; the uploaded frames are not stored.
 */
class LivenessLabController extends Controller
{
    public function index(Request $request)
    {
        $this->allow($request);

        return view('admin.liveness-lab', $this->data() + ['last' => null]);
    }

    public function run(Request $request, LivenessVerifier $liveness, ReplayGuard $guard)
    {
        $this->allow($request);
        $data = $request->validate([
            'sample_type' => ['required', Rule::in(LivenessLabTest::SAMPLE_TYPES)],
            'challenge' => ['required', 'in:none,blink,turn_head'],
            'note' => ['nullable', 'string', 'max:255'],
            'frames' => ['required', 'array', 'min:1', 'max:'.config('attendance.liveness.burst_max_frames')],
            'frames.*' => ['image', 'max:'.config('attendance.face.max_upload_kb')],
        ]);

        $paths = array_map(fn ($f) => $f->getRealPath(), $request->file('frames'));
        $signals = ['frames' => count($paths)];

        try {
            $result = $liveness->check($paths[0], ['frames' => $paths, 'challenge' => $data['challenge']]);
            $row = ['score' => $result->score, 'passed' => $result->passed, 'reason' => $result->reason,
                'model_version' => $result->modelVersion, 'signals' => $result->signals + $signals];
        } catch (LivenessServiceUnavailable $e) {
            $row = ['score' => null, 'passed' => null, 'reason' => 'service_unavailable', 'model_version' => null, 'signals' => $signals];
        }

        // Burst checks that need no service (EXIF, identical frames). The per-employee duplicate check is not used here.
        $row['signals'] += ['burst_problem' => $guard->burstProblem($paths)];

        $test = LivenessLabTest::create($row + [
            'user_id' => $request->user()->id,
            'sample_type' => $data['sample_type'],
            'challenge' => $data['challenge'],
            'note' => $data['note'] ?? null,
            'created_at' => now(),
        ]);
        ActivityLogger::access('liveness_lab', $test->id, 'tested');

        return view('admin.liveness-lab', $this->data() + ['last' => $test]);
    }

    private function data(): array
    {
        return [
            'minScore' => (float) Setting::get('liveness_min_score'),
            'driver' => config('attendance.liveness.driver'),
            'summary' => LivenessLabTest::query()
                ->whereNotNull('score')
                ->select('sample_type', DB::raw('count(*) as n'), DB::raw('min(score) as min_score'),
                    DB::raw('avg(score) as avg_score'), DB::raw('max(score) as max_score'))
                ->groupBy('sample_type')->orderBy('sample_type')->get(),
            'recent' => LivenessLabTest::latest('id')->limit(20)->get(),
        ];
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user()->can('view-face-data'), 403);
    }
}
