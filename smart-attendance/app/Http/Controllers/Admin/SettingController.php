<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\ActivityLogger;
use App\Services\Face\FaceVerifier;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    /** key => validation rule */
    protected function rules(): array
    {
        return [
            'checkout_verification_mode' => ['required', 'in:full,gps_and_face,gps_only'],
            'checkout_update_window_minutes' => ['required', 'integer', 'min:0', 'max:240'],
            'min_work_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'max_open_hours' => ['required', 'integer', 'min:1', 'max:48'],
            'nonce_ttl_minutes' => ['required', 'integer', 'min:1', 'max:30'],
            'office_latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'office_longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'gps_radius_m' => ['required', 'numeric', 'min:1', 'max:1000'],
            'gps_max_accuracy_m' => ['required', 'numeric', 'min:1', 'max:500'],
            'gps_max_attempts' => ['required', 'integer', 'min:1', 'max:10'],
            'face_match_threshold' => ['required', 'numeric', 'min:0.05', 'max:0.99'],
            'face_min_quality' => ['required', 'numeric', 'min:0', 'max:1'],
            'face_max_attempts' => ['required', 'integer', 'min:1', 'max:10'],
            'liveness_min_score' => ['required', 'numeric', 'min:0.05', 'max:0.99'],
            'liveness_borderline_margin' => ['required', 'numeric', 'min:0', 'max:0.5'],
            'liveness_challenge' => ['required', 'in:none,blink,turn_head'],
            'liveness_duplicate_days' => ['required', 'integer', 'min:1', 'max:365'],
            'retention_selfie_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'retention_gps_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'retention_attempt_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'retention_attendance_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'retention_audit_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'retention_replaced_biometric_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'leaver_biometric_days' => ['required', 'integer', 'min:1', 'max:3650'],
        ];
    }

    public function edit(Request $request)
    {
        $this->allow($request);

        $values = [];
        foreach (array_keys($this->rules()) as $key) {
            $values[$key] = Setting::get($key);
        }
        $values['breaks_enabled'] = (bool) Setting::get('breaks_enabled');

        return view('admin.settings', [
            'values' => $values,
            'faceDriver' => config('attendance.face.driver'),
            'faceHealth' => app(FaceVerifier::class)->health(),
            'livenessDriver' => config('attendance.liveness.driver'),
        ]);
    }

    public function update(Request $request)
    {
        $this->allow($request);

        $data = $request->validate($this->rules() + ['reason' => ['required', 'string', 'max:500']]);
        $data['breaks_enabled'] = $request->boolean('breaks_enabled');
        $reason = $data['reason'];
        unset($data['reason']);

        $old = $new = [];
        foreach ($data as $key => $value) {
            $current = Setting::get($key);
            if ($current != $value) {
                $old[$key] = $current;
                $new[$key] = $value;
                Setting::put($key, $value, $request->user()->id);
            }
        }

        if ($new) {
            ActivityLogger::audit('settings.updated', null, $old, $new, $reason);
        }

        return back()->with('status', 'Settings saved.');
    }

    protected function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-settings'), 403);
    }
}
