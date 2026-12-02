<?php

namespace App\Services\Location;

final class LocationResult
{
    public const VERIFIED = 'location_verified';
    public const OUTSIDE_RADIUS = 'rejected_outside_radius';
    public const LOW_ACCURACY = 'low_accuracy';               // AttendanceService turns this into a retry or pending_low_accuracy
    public const UNAVAILABLE = 'pending_location_unavailable';
    public const NOT_CONFIGURED = 'pending_office_not_configured';

    /**
     * @param  list<array{lat: float, lng: float, accuracy: float, distance_m: ?float}>  $readings  every reading, with server distance
     */
    public function __construct(
        public readonly string $result,
        public readonly ?float $distanceM = null,
        public readonly ?float $accuracyM = null,
        public readonly bool $borderline = false,
        public readonly array $readings = [],
    ) {}
}
