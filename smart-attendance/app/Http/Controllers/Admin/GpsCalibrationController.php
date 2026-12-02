<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\Location\GpsCalibrationService;
use Illuminate\Http\Request;

class GpsCalibrationController extends Controller
{
    public function index(Request $request)
    {
        $this->allow($request);

        return view('admin.gps-calibration', ['analysis' => null] + $this->current());
    }

    public function analyze(Request $request, GpsCalibrationService $service)
    {
        $this->allow($request);

        $readings = json_decode((string) $request->input('readings'), true);
        $readings = validator(['readings' => is_array($readings) ? $readings : []], [
            'readings' => ['required', 'array', 'min:3', 'max:200'],
            'readings.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'readings.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'readings.*.accuracy' => ['required', 'numeric', 'min:0'],
        ], ['readings.min' => 'Record at least 3 readings.', 'readings.required' => 'No readings were recorded.'])->validate()['readings'];

        return view('admin.gps-calibration', [
            'analysis' => $service->analyze($readings),
            'label' => substr((string) $request->input('label'), 0, 100),
        ] + $this->current());
    }

    public function apply(Request $request, GpsCalibrationService $service)
    {
        $this->allow($request);
        $data = $request->validate([
            'gps_radius_m' => ['required', 'integer', 'min:1', 'max:1000'],
            'gps_max_accuracy_m' => ['required', 'integer', 'min:1', 'max:500'],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $service->applyThresholds($data['gps_radius_m'], $data['gps_max_accuracy_m'], $data['reason'], $request->user()->id);

        return redirect()->route('admin.gps-calibration')->with('status', 'GPS thresholds saved.');
    }

    public function setOffice(Request $request, GpsCalibrationService $service)
    {
        $this->allow($request);
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'reason' => ['required', 'string', 'max:500'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Tick the box to confirm you are standing at the office point.']);

        $service->setOfficePoint((float) $data['latitude'], (float) $data['longitude'], $data['reason'], $request->user()->id);

        return redirect()->route('admin.gps-calibration')->with('status', 'Office point saved.');
    }

    private function current(): array
    {
        return ['current' => [
            'office_latitude' => Setting::get('office_latitude'),
            'office_longitude' => Setting::get('office_longitude'),
            'gps_radius_m' => Setting::get('gps_radius_m'),
            'gps_max_accuracy_m' => Setting::get('gps_max_accuracy_m'),
        ]];
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-settings'), 403);
    }
}
