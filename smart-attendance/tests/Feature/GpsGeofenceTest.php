<?php

namespace Tests\Feature;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\GpsReading;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Location\Geo;
use App\Services\Location\GpsLocationVerifier;
use App\Services\Location\LocationResult;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithFace;
use Tests\Concerns\InteractsWithGps;
use Tests\TestCase;

class GpsGeofenceTest extends TestCase
{
    use InteractsWithFace, InteractsWithGps, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->setUpOffice(radius: 5, maxAccuracy: 10);
        $this->setUpFace();
        WorkSchedule::create([
            'name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true,
        ]);
        Carbon::setTestNow('2026-12-02 08:55:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(): User
    {
        return $this->registerFace(User::factory()->create()->assignRole('Employee'));
    }

    private function scan(User $user, array $data, ?string $token = null)
    {
        $request = $this->actingAs($user)
            ->withSession(['attendance_nonce' => ['value' => 'n', 'expires_at' => now()->addMinutes(2)->timestamp]]);
        if ($token) {
            $request = $request->withCookie(config('attendance.device_cookie'), $token);
        }

        return $request->post('/attendance', ['nonce' => 'n'] + $data + ['selfie' => $this->selfie()]);
    }

    private function lastAttempt(): AttendanceAttempt
    {
        return AttendanceAttempt::latest('id')->firstOrFail();
    }

    // ---------- Haversine ----------

    public static function distances(): array
    {
        return ['0 m' => [0.0], '3 m' => [3.0], '5 m' => [5.0], '6 m' => [6.0], '100 m' => [100.0]];
    }

    #[DataProvider('distances')]
    public function test_haversine_with_known_offsets(float $metres): void
    {
        $lat2 = $this->officeLat + $this->metresToLat($metres);

        $this->assertEqualsWithDelta($metres, Geo::distance($this->officeLat, $this->officeLng, $lat2, $this->officeLng), 0.001);
    }

    public function test_haversine_known_city_distance(): void
    {
        // KLCC to KL Sentral, about 4.0 km apart
        $this->assertEqualsWithDelta(4000, Geo::distance(3.1579, 101.7116, 3.1340, 101.6865), 300);
    }

    // ---------- decision table (verifier) ----------

    private function verify(float $metresNorth, float $accuracy): LocationResult
    {
        return (new GpsLocationVerifier)->verify(json_decode($this->gpsAt($metresNorth, $accuracy, 1), true), [
            'latitude' => $this->officeLat, 'longitude' => $this->officeLng, 'radius_m' => 5, 'max_accuracy_m' => 10,
        ]);
    }

    public function test_decision_table(): void
    {
        $this->assertSame(LocationResult::VERIFIED, $this->verify(3, 4)->result);
        $this->assertSame(LocationResult::VERIFIED, $this->verify(4.9, 10)->result);
        $this->assertSame(LocationResult::OUTSIDE_RADIUS, $this->verify(6, 4)->result);
        $this->assertSame(LocationResult::LOW_ACCURACY, $this->verify(2, 25)->result);
        $this->assertSame(LocationResult::UNAVAILABLE, (new GpsLocationVerifier)->verify([], [
            'latitude' => 1.0, 'longitude' => 1.0, 'radius_m' => 5, 'max_accuracy_m' => 10,
        ])->result);
    }

    public function test_borderline_flag_uses_the_accuracy_circle(): void
    {
        $this->assertTrue($this->verify(7, 4)->borderline);   // 3..11 crosses 5
        $this->assertTrue($this->verify(3, 4)->borderline);   // -1..7 crosses 5
        $this->assertFalse($this->verify(1, 2)->borderline);  // -1..3 fully inside
        $this->assertFalse($this->verify(20, 4)->borderline); // 16..24 fully outside
    }

    public function test_the_reading_with_best_accuracy_is_used(): void
    {
        $readings = [
            ['lat' => $this->officeLat + $this->metresToLat(50), 'lng' => $this->officeLng, 'accuracy' => 30],
            ['lat' => $this->officeLat + $this->metresToLat(2), 'lng' => $this->officeLng, 'accuracy' => 3],
        ];
        $result = (new GpsLocationVerifier)->verify($readings, ['latitude' => $this->officeLat, 'longitude' => $this->officeLng, 'radius_m' => 5, 'max_accuracy_m' => 10]);

        $this->assertSame(LocationResult::VERIFIED, $result->result);
        $this->assertEqualsWithDelta(2, $result->distanceM, 0.01);
        $this->assertCount(2, $result->readings);
    }

    // ---------- full flow ----------

    public function test_inside_radius_checks_in_and_stores_every_reading(): void
    {
        $user = $this->employee();

        $this->scan($user, ['gps_readings' => $this->gpsAt(2, 4, 5)]);

        $attempt = $this->lastAttempt();
        $this->assertSame('location_verified', $attempt->location_result);
        $this->assertSame('present_on_time', $attempt->final_result);
        $this->assertEqualsWithDelta(2, $attempt->distance_m, 0.2); // test readings carry a few cm of jitter
        $this->assertEquals(4, $attempt->accuracy_m);
        $this->assertSame(5, GpsReading::where('attempt_id', $attempt->id)->count());
        $this->assertSame('present_on_time', AttendanceRecord::firstOrFail()->status);
    }

    public function test_outside_radius_is_rejected_for_hr_and_employee_can_scan_again(): void
    {
        $user = $this->employee();

        $this->scan($user, ['gps_readings' => $this->gpsAt(40)])->assertSessionHas('attendance_flash.kind', 'rejected');

        $rejected = AttendanceRecord::firstOrFail();
        $this->assertSame('rejected', $rejected->status);
        $this->assertTrue($rejected->needs_review);
        $this->assertStringContainsString('Outside office radius', $rejected->review_reason);
        $this->assertSame('rejected_outside_radius', $this->lastAttempt()->final_result);
        $day = AttendanceDay::firstOrFail();
        $this->assertSame('unverified', $day->status);
        $this->assertSame('pending_review', $day->day_status);

        // Walks in and scans again: same day record, valid check-in, rejected one kept as history.
        Carbon::setTestNow('2026-12-02 08:58:00');
        $this->scan($user, ['gps_readings' => $this->gpsAt(1)]);

        $this->assertSame(1, AttendanceDay::count());
        $day->refresh();
        $this->assertSame('open', $day->status);
        $this->assertSame('present', $day->day_status);
        $this->assertSame('present_on_time', $day->checkIn->status);
        $this->assertNotNull($rejected->fresh()->superseded_at);
    }

    public function test_low_accuracy_asks_to_retry_then_goes_pending_on_the_third_try(): void
    {
        $user = $this->employee();

        $this->scan($user, ['gps_readings' => $this->gpsAt(1, 30)])->assertSessionHas('attendance_flash.kind', 'retry');
        $this->scan($user, ['gps_readings' => $this->gpsAt(1, 30)])->assertSessionHas('attendance_flash.message', fn ($m) => str_contains($m, 'try 2 of 3'));
        $this->assertSame(0, AttendanceRecord::count());

        $this->scan($user, ['gps_readings' => $this->gpsAt(1, 30)])->assertSessionHas('attendance_flash.kind', 'pending');

        $record = AttendanceRecord::firstOrFail();
        $this->assertSame('pending_verification', $record->status);
        $this->assertTrue($record->needs_review);
        $this->assertSame('pending_low_accuracy', $this->lastAttempt()->final_result);
        $this->assertSame('open', AttendanceDay::firstOrFail()->status); // evening check-out still works
        $this->assertSame(2, AttendanceAttempt::where('final_result', 'retry_low_accuracy')->count());
    }

    public function test_a_good_reading_after_a_weak_one_checks_in_normally(): void
    {
        $user = $this->employee();
        $this->scan($user, ['gps_readings' => $this->gpsAt(1, 30)]);
        $this->scan($user, ['gps_readings' => $this->gpsAt(1, 4)]);

        $this->assertSame('present_on_time', AttendanceRecord::firstOrFail()->status);
    }

    public function test_permission_denied_cannot_proceed(): void
    {
        $user = $this->employee();

        $this->scan($user, ['gps_error' => 'denied'])->assertSessionHas('attendance_flash.kind', 'location_denied');

        $this->assertSame(0, AttendanceRecord::count());
        $this->assertSame(0, AttendanceDay::count());
        $this->assertSame('location_permission_denied', $this->lastAttempt()->final_result);
    }

    public function test_unavailable_or_timeout_goes_to_pending_not_absent(): void
    {
        foreach (['unavailable', 'timeout'] as $error) {
            $user = $this->employee();
            $this->scan($user, ['gps_error' => $error]);

            $record = AttendanceRecord::where('user_id', $user->id)->firstOrFail();
            $this->assertSame('pending_verification', $record->status);
            $this->assertSame('pending_location_unavailable', $this->lastAttempt()->final_result);
        }
    }

    public function test_office_not_configured_never_creates_a_present_status(): void
    {
        Setting::put('office_latitude', null);
        $this->scan($this->employee(), $this->goodGps());

        $this->assertSame('pending_verification', AttendanceRecord::firstOrFail()->status);
        $this->assertSame('pending_office_not_configured', $this->lastAttempt()->final_result);
    }

    public function test_server_ignores_any_distance_sent_by_the_browser(): void
    {
        $readings = json_decode($this->gpsAt(80), true);
        $readings = array_map(fn ($r) => $r + ['distance' => 0, 'distance_m' => 0], $readings);

        $this->scan($this->employee(), ['gps_readings' => json_encode($readings), 'distance_m' => 0, 'distance' => 0]);

        $this->assertSame('rejected_outside_radius', $this->lastAttempt()->final_result);
        $this->assertEqualsWithDelta(80, $this->lastAttempt()->distance_m, 1);
    }

    public function test_invalid_coordinates_are_rejected_by_validation(): void
    {
        $this->scan($this->employee(), ['gps_readings' => json_encode([['lat' => 999, 'lng' => 0, 'accuracy' => 5]])])
            ->assertSessionHasErrors('readings.0.lat');
        $this->assertSame(0, AttendanceAttempt::count());
    }

    public function test_borderline_values_are_stored_on_the_attempt(): void
    {
        $this->scan($this->employee(), ['gps_readings' => $this->gpsAt(4, 3, 1)]);

        $attempt = $this->lastAttempt();
        $this->assertTrue($attempt->location_borderline);
        $this->assertSame('location_verified', $attempt->location_result);
    }

    // ---------- spoofing flags ----------

    public function test_zero_accuracy_and_no_variation_are_flagged_but_not_rejected(): void
    {
        $same = ['lat' => $this->officeLat, 'lng' => $this->officeLng, 'accuracy' => 0];
        $this->scan($this->employee(), ['gps_readings' => json_encode([$same, $same, $same])]);

        $attempt = $this->lastAttempt();
        $this->assertContains('zero_accuracy', $attempt->gps_flags);
        $this->assertContains('no_variation', $attempt->gps_flags);
        $record = AttendanceRecord::firstOrFail();
        $this->assertSame('present_on_time', $record->status);
        $this->assertTrue($record->needs_review);
        $this->assertStringContainsString('GPS flags', $record->review_reason);
    }

    public function test_identical_coordinates_across_attempts_and_users_are_flagged(): void
    {
        $fixed = json_encode([['lat' => $this->officeLat, 'lng' => $this->officeLng, 'accuracy' => 4]]);

        $user = $this->employee();
        foreach (['08:55', '18:05', '18:10', '18:12'] as $i => $time) {
            Carbon::setTestNow("2026-12-02 $time:00");
            $this->scan($user, ['gps_readings' => $fixed, 'confirm' => 1, 'action' => $i >= 2 ? 'update' : 'scan']);
        }
        $this->assertContains('repeated_coordinates_user', $this->lastAttempt()->gps_flags);

        Carbon::setTestNow('2026-12-03 08:55:00');
        foreach (range(1, 3) as $_) {
            $this->scan($this->employee(), ['gps_readings' => $fixed]);
        }
        $this->scan($this->employee(), ['gps_readings' => $fixed]);
        $this->assertContains('repeated_coordinates_many_users', $this->lastAttempt()->gps_flags);
    }

    public function test_impossible_speed_between_attempts_is_flagged(): void
    {
        $user = $this->employee();
        $this->scan($user, ['gps_readings' => json_encode([['lat' => 3.80, 'lng' => 101.6869, 'accuracy' => 5]])]); // ~74 km away, rejected

        Carbon::setTestNow('2026-12-02 08:57:00');
        $this->scan($user, ['gps_readings' => $this->gpsAt(1)]);

        $this->assertContains('impossible_speed', $this->lastAttempt()->gps_flags);
    }

    public function test_mock_location_user_agent_is_flagged(): void
    {
        $this->withHeader('User-Agent', 'Mozilla/5.0 FakeGPS/2.1')->scan($this->employee(), $this->goodGps());

        $this->assertContains('mock_location_hint', $this->lastAttempt()->gps_flags);
    }

    public function test_gps_readings_are_append_only(): void
    {
        $this->scan($this->employee(), $this->goodGps());
        $reading = GpsReading::firstOrFail();

        $this->expectException(LogicException::class);
        $reading->update(['latitude' => 0]);
    }

    // ---------- check-out modes ----------

    public static function checkoutModes(): array
    {
        return ['full' => ['full'], 'gps_and_face' => ['gps_and_face'], 'gps_only' => ['gps_only']];
    }

    #[DataProvider('checkoutModes')]
    public function test_check_out_requires_gps_in_every_mode(string $mode): void
    {
        Setting::put('checkout_verification_mode', $mode);
        $user = $this->employee();
        $token = $this->scan($user, $this->goodGps())->getCookie(config('attendance.device_cookie'))->getValue();

        // Outside the office: rejected, day stays open so they can scan again.
        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scan($user, ['gps_readings' => $this->gpsAt(300)], $token);
        $day = AttendanceDay::firstOrFail();
        $this->assertSame('open', $day->fresh()->status);
        $this->assertSame('rejected', AttendanceRecord::where('type', 'out')->firstOrFail()->status);

        // No GPS at all: pending, day closes, HR reviews.
        Carbon::setTestNow('2026-12-02 18:07:00');
        $this->scan($user, ['gps_error' => 'unavailable'], $token);
        $this->assertSame('closed', $day->fresh()->status);
        $this->assertSame('pending_verification', $day->fresh()->checkOut->status);
    }

    public function test_verified_check_out_in_gps_only_mode(): void
    {
        Setting::put('checkout_verification_mode', 'gps_only');
        $user = $this->employee();
        $token = $this->scan($user, $this->goodGps())->getCookie(config('attendance.device_cookie'))->getValue();
        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scan($user, $this->goodGps(), $token);

        $this->assertSame('checked_out', AttendanceDay::firstOrFail()->checkOut->status);
    }

    public function test_close_day_does_not_mark_a_rejected_check_in_absent(): void
    {
        $user = $this->employee();
        $this->scan($user, ['gps_readings' => $this->gpsAt(500)]);

        Carbon::setTestNow('2026-12-02 23:59:00');
        $this->artisan('attendance:close-day', ['--date' => '2026-12-02']);

        $this->assertSame(1, AttendanceDay::count());
        $this->assertSame('pending_review', AttendanceDay::firstOrFail()->day_status);
    }

    // ---------- calibration page ----------

    public function test_calibration_page_is_for_manage_settings_only(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('Super Admin'))->get('/admin/gps-calibration')->assertOk();
        $this->actingAs(User::factory()->create()->assignRole('HR Admin'))->get('/admin/gps-calibration')->assertOk();
        $this->actingAs(User::factory()->create()->assignRole('Management'))->get('/admin/gps-calibration')->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('Management'))->post('/admin/gps-calibration/apply', [])->assertForbidden();
    }

    public function test_calibration_analysis_recommends_thresholds(): void
    {
        $readings = [];
        foreach ([1, 2, 2, 3, 3, 3, 4, 4, 6, 8] as $i => $metres) {
            $readings[] = ['lat' => $this->officeLat + $this->metresToLat($metres), 'lng' => $this->officeLng, 'accuracy' => 3 + $i];
        }

        $this->actingAs(User::factory()->create()->assignRole('Super Admin'))
            ->post('/admin/gps-calibration/analyze', ['readings' => json_encode($readings)])
            ->assertOk()
            ->assertViewHas('analysis', function ($a) {
                return $a['count'] === 10
                    && $a['accuracy']['min'] == 3 && $a['accuracy']['max'] == 12
                    && abs($a['error']['max'] - 8) < 0.1
                    && $a['recommended']['gps_max_accuracy_m'] === 11   // p90 of accuracy 3..12
                    && $a['recommended']['gps_radius_m'] === 11;        // p95 error is 8, never below accuracy
            });
    }

    public function test_applying_thresholds_and_office_point_is_audited(): void
    {
        $admin = User::factory()->create()->assignRole('Super Admin');

        $this->actingAs($admin)->post('/admin/gps-calibration/apply', ['gps_radius_m' => 12, 'gps_max_accuracy_m' => 15])
            ->assertSessionHasErrors('reason');
        $this->actingAs($admin)->post('/admin/gps-calibration/apply', ['gps_radius_m' => 12, 'gps_max_accuracy_m' => 15, 'reason' => 'Measured at entrance'])
            ->assertRedirect('/admin/gps-calibration');
        $this->assertEquals(12, Setting::get('gps_radius_m'));

        $this->actingAs($admin)->post('/admin/gps-calibration/office', ['latitude' => 3.2, 'longitude' => 101.7, 'reason' => 'New office'])
            ->assertSessionHasErrors('confirm');
        $this->actingAs($admin)->post('/admin/gps-calibration/office', ['latitude' => 3.2, 'longitude' => 101.7, 'reason' => 'New office', 'confirm' => 1]);
        $this->assertEquals(3.2, Setting::get('office_latitude'));

        $applied = AuditLog::where('action', 'gps.calibration_applied')->firstOrFail();
        $this->assertEquals(5, $applied->old_values['gps_radius_m']);
        $this->assertEquals(12, $applied->new_values['gps_radius_m']);
        $this->assertTrue(AuditLog::where('action', 'gps.office_point_set')->where('reason', 'New office')->exists());
    }
}
