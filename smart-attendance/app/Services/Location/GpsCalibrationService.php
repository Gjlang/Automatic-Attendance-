<?php

namespace App\Services\Location;

use App\Models\Setting;
use App\Services\ActivityLogger;

/**
 * Calibration readings taken by an admin standing at the office (entrance first).
 *
 * "Error" = server distance of each reading from the configured office point (when set).
 * Recommendations:
 *   gps_max_accuracy_m = 90th percentile of reported accuracy (rounded up): 9 of 10 good scans pass
 *   gps_radius_m       = 95th percentile of the error (rounded up), never below the accuracy threshold
 *                        when no office point is set yet, it falls back to the accuracy percentile.
 * One spot only measures GPS noise. Add the size of the area people scan from (see README "On-site GPS test").
 */
class GpsCalibrationService
{
    /** @param list<array{lat: float, lng: float, accuracy: float}> $readings */
    public function analyze(array $readings): array
    {
        $lat = Setting::get('office_latitude');
        $lng = Setting::get('office_longitude');
        $configured = $lat !== null && $lng !== null;

        $accuracy = array_map(fn ($r) => (float) $r['accuracy'], $readings);
        $errors = $configured
            ? array_map(fn ($r) => Geo::distance((float) $r['lat'], (float) $r['lng'], (float) $lat, (float) $lng), $readings)
            : [];

        $recAccuracy = (int) ceil($this->percentile($accuracy, 90));
        $recRadius = (int) max($recAccuracy, ceil($configured ? $this->percentile($errors, 95) : $this->percentile($accuracy, 95)));

        return [
            'count' => count($readings),
            'office_configured' => $configured,
            'accuracy' => $this->stats($accuracy),
            'error' => $configured ? $this->stats($errors) : null,
            'centroid' => [
                'lat' => round(array_sum(array_column($readings, 'lat')) / max(1, count($readings)), 7),
                'lng' => round(array_sum(array_column($readings, 'lng')) / max(1, count($readings)), 7),
            ],
            'recommended' => ['gps_radius_m' => max(1, $recRadius), 'gps_max_accuracy_m' => max(1, $recAccuracy)],
        ];
    }

    public function applyThresholds(int $radius, int $maxAccuracy, string $reason, int $userId): void
    {
        $this->put(['gps_radius_m' => $radius, 'gps_max_accuracy_m' => $maxAccuracy], 'gps.calibration_applied', $reason, $userId);
    }

    public function setOfficePoint(float $lat, float $lng, string $reason, int $userId): void
    {
        $this->put(['office_latitude' => $lat, 'office_longitude' => $lng], 'gps.office_point_set', $reason, $userId);
    }

    private function put(array $values, string $action, string $reason, int $userId): void
    {
        $old = [];
        foreach ($values as $key => $value) {
            $old[$key] = Setting::get($key);
            Setting::put($key, $value, $userId);
        }
        ActivityLogger::audit($action, null, $old, $values, $reason);
    }

    private function stats(array $values): array
    {
        return $values === []
            ? ['min' => null, 'avg' => null, 'max' => null]
            : ['min' => round(min($values), 1), 'avg' => round(array_sum($values) / count($values), 1), 'max' => round(max($values), 1)];
    }

    /** Nearest-rank percentile. */
    private function percentile(array $values, int $p): float
    {
        if ($values === []) {
            return 0.0;
        }
        sort($values);

        return (float) $values[max(0, (int) ceil($p / 100 * count($values)) - 1)];
    }
}
