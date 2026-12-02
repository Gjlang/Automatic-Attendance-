<?php

namespace Tests\Concerns;

use App\Models\Setting;
use App\Services\Location\Geo;

/** Test office point and browser-like GPS readings (as the attendance page sends them). */
trait InteractsWithGps
{
    protected float $officeLat = 3.1390000;

    protected float $officeLng = 101.6869000;

    private static int $gpsCounter = 0;

    protected function setUpOffice(float $radius = 5, float $maxAccuracy = 10): void
    {
        Setting::put('office_latitude', $this->officeLat);
        Setting::put('office_longitude', $this->officeLng);
        Setting::put('gps_radius_m', $radius);
        Setting::put('gps_max_accuracy_m', $maxAccuracy);
    }

    /** Degrees of latitude for $metres north (exact along a meridian on the Haversine sphere). */
    protected function metresToLat(float $metres): float
    {
        return rad2deg($metres / Geo::EARTH_RADIUS_M);
    }

    /**
     * JSON readings $metresNorth of the office. Each call is shifted by ~1 cm so repeated scans
     * do not trip the "identical coordinates" spoofing flag.
     */
    protected function gpsAt(float $metresNorth, float $accuracy = 4, int $count = 3): string
    {
        $shift = (++self::$gpsCounter % 50) * 1e-7; // at most ~5 cm, keeps distances exact enough
        $readings = [];
        for ($i = 0; $i < $count; $i++) {
            $readings[] = [
                'lat' => $this->officeLat + $this->metresToLat($metresNorth) + $shift,
                'lng' => $this->officeLng + $i * 1e-7,
                'accuracy' => $accuracy + $i,
            ];
        }

        return json_encode($readings);
    }

    protected function goodGps(): array
    {
        return ['gps_readings' => $this->gpsAt(1)];
    }
}
