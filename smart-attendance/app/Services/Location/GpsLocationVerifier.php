<?php

namespace App\Services\Location;

/**
 * Spec section 5 decision table, using the reading with the best (lowest) accuracy:
 *   accuracy > threshold                 -> low_accuracy (caller decides retry or pending_low_accuracy)
 *   distance <= radius                   -> location_verified
 *   distance >  radius                   -> rejected_outside_radius
 * Borderline when the accuracy circle crosses the radius: distance - accuracy <= radius < distance + accuracy.
 * Any distance the browser might send is ignored: distance is always computed here.
 */
class GpsLocationVerifier implements LocationVerifier
{
    public function verify(array $readings, array $office): LocationResult
    {
        if ($readings === []) {
            return new LocationResult(LocationResult::UNAVAILABLE);
        }

        $configured = $office['latitude'] !== null && $office['longitude'] !== null;

        $withDistance = array_map(fn (array $r) => [
            'lat' => (float) $r['lat'],
            'lng' => (float) $r['lng'],
            'accuracy' => (float) $r['accuracy'],
            'distance_m' => $configured
                ? round(Geo::distance((float) $r['lat'], (float) $r['lng'], (float) $office['latitude'], (float) $office['longitude']), 2)
                : null,
        ] + $r, $readings);

        if (! $configured) {
            return new LocationResult(LocationResult::NOT_CONFIGURED, readings: $withDistance);
        }

        $best = collect($withDistance)->sortBy('accuracy')->first();
        $distance = $best['distance_m'];
        $accuracy = $best['accuracy'];
        $radius = (float) $office['radius_m'];
        $borderline = $distance - $accuracy <= $radius && $radius < $distance + $accuracy;

        $result = match (true) {
            $accuracy > (float) $office['max_accuracy_m'] => LocationResult::LOW_ACCURACY,
            $distance <= $radius => LocationResult::VERIFIED,
            default => LocationResult::OUTSIDE_RADIUS,
        };

        return new LocationResult($result, $distance, $accuracy, $borderline, $withDistance);
    }
}
