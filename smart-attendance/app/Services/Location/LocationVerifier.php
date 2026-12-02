<?php

namespace App\Services\Location;

/**
 * Decides whether a set of readings proves the employee is at the office.
 *
 * Default: GpsLocationVerifier (browser GPS). Extension point: an NFC tag or Bluetooth beacon verifier can
 * implement this same interface (readings = tag/beacon scans, office = expected tag/beacon ids) and be selected
 * with config('attendance.location_driver') in AppServiceProvider, without touching AttendanceService.
 */
interface LocationVerifier
{
    /**
     * @param  list<array{lat: float, lng: float, accuracy: float, mocked?: bool}>  $readings
     * @param  array{latitude: ?float, longitude: ?float, radius_m: float, max_accuracy_m: float}  $office
     */
    public function verify(array $readings, array $office): LocationResult;
}
