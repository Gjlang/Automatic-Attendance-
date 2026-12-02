<?php

namespace App\Services\Location;

use App\Models\GpsReading;
use App\Models\User;

/**
 * Suspicious-GPS signals, stored in attendance_attempts.gps_flags and gps_readings.flags for HR.
 *
 * IMPORTANT: browser GPS cannot fully prevent spoofing. A rooted/jailbroken phone or a mock-location app can
 * feed any coordinates to the browser, and the browser does not tell us. These flags only catch careless or
 * repeated spoofing; face match and liveness (Phases 4-5) are the real defence against someone else scanning.
 */
class GpsFlagDetector
{
    /**
     * @param  list<array{lat: float, lng: float, accuracy: float, mocked?: bool}>  $readings
     * @return list<string>
     */
    public function detect(User $user, array $readings, ?string $userAgent): array
    {
        if ($readings === []) {
            return [];
        }

        $cfg = config('attendance.gps');
        $flags = [];

        if (collect($readings)->contains(fn ($r) => (float) $r['accuracy'] === 0.0)) {
            $flags[] = 'zero_accuracy';
        }

        if (count($readings) >= 3 && collect($readings)->map(fn ($r) => $this->key($r).'|'.$r['accuracy'])->unique()->count() === 1) {
            $flags[] = 'no_variation';
        }

        if (collect($readings)->contains(fn ($r) => ! empty($r['mocked']))
            || ($userAgent && preg_match($cfg['mock_user_agent_pattern'], $userAgent))) {
            $flags[] = 'mock_location_hint';
        }

        $best = collect($readings)->sortBy('accuracy')->first();
        [$lat, $lng] = [round((float) $best['lat'], 7), round((float) $best['lng'], 7)];
        $since = now()->subDays($cfg['repeat_lookback_days']);

        // Real GPS practically never returns the exact same 7-decimal position twice.
        $same = GpsReading::query()
            ->join('attendance_attempts', 'attendance_attempts.id', '=', 'gps_readings.attempt_id')
            ->where('gps_readings.latitude', $lat)
            ->where('gps_readings.longitude', $lng)
            ->where('gps_readings.created_at', '>=', $since);

        if ((clone $same)->where('attendance_attempts.user_id', $user->id)->distinct()->count('gps_readings.attempt_id') >= $cfg['repeat_attempts_threshold']) {
            $flags[] = 'repeated_coordinates_user';
        }
        if ((clone $same)->where('attendance_attempts.user_id', '!=', $user->id)->distinct()->count('attendance_attempts.user_id') >= $cfg['repeat_users_threshold']) {
            $flags[] = 'repeated_coordinates_many_users';
        }

        $previous = GpsReading::query()
            ->join('attendance_attempts', 'attendance_attempts.id', '=', 'gps_readings.attempt_id')
            ->where('attendance_attempts.user_id', $user->id)
            ->latest('gps_readings.created_at')
            ->first(['gps_readings.latitude', 'gps_readings.longitude', 'gps_readings.created_at']);

        if ($previous) {
            $metres = Geo::distance($previous->latitude, $previous->longitude, (float) $best['lat'], (float) $best['lng']);
            $seconds = max(1, abs(now()->getTimestamp() - $previous->created_at->getTimestamp()));
            if ($metres >= $cfg['speed_min_distance_m'] && $metres / $seconds > $cfg['max_speed_mps']) {
                $flags[] = 'impossible_speed';
            }
        }

        return $flags;
    }

    private function key(array $r): string
    {
        return round((float) $r['lat'], 7).','.round((float) $r['lng'], 7);
    }
}
