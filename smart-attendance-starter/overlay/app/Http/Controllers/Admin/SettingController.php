<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\ActivityLogger;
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

        return view('admin.settings', compact('values'));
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
