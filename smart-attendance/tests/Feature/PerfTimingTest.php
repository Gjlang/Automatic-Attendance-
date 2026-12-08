<?php

namespace Tests\Feature;

use App\Logging\RedactSensitiveData;
use App\Models\AttendanceAttempt;
use App\Models\AttendanceRecord;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\PerfTimer;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\InteractsWithFace;
use Tests\Concerns\InteractsWithGps;
use Tests\TestCase;

/** Scan timing (perf_timing_enabled): off by default, durations only, never changes the outcome. */
class PerfTimingTest extends TestCase
{
    use InteractsWithFace, InteractsWithGps, RefreshDatabase;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->setUpOffice();
        $this->setUpFace();
        WorkSchedule::create([
            'name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true,
        ]);
        Carbon::setTestNow('2026-12-02 08:55:00');

        $this->log = tempnam(sys_get_temp_dir(), 'perf');
        config(['logging.channels.perf' => ['driver' => 'single', 'path' => $this->log, 'level' => 'info',
            'tap' => config('logging.channels.perf.tap')]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        @unlink($this->log);
        parent::tearDown();
    }

    private function scan(User $user, array $data = [])
    {
        return $this->actingAs($user)
            ->withSession(['attendance_nonce' => ['value' => 'n', 'expires_at' => now()->addMinutes(2)->timestamp]])
            ->post('/attendance', ['nonce' => 'n', 'selfie' => $this->selfie(640)] + $data + $this->goodGps());
    }

    private function employee(): User
    {
        return $this->registerFace(User::factory()->create()->assignRole('Employee'), 640);
    }

    public function test_off_by_default_no_header_no_log_no_page_field(): void
    {
        $user = $this->employee();
        $this->assertFalse((bool) Setting::get('perf_timing_enabled'));

        $this->actingAs($user)->get('/attendance')->assertOk()->assertDontSee('name="client_timing"', false);
        $response = $this->scan($user, ['client_timing' => '{"tap":5}']);

        $this->assertFalse($response->headers->has('Server-Timing'));
        $this->assertSame('', (string) file_get_contents($this->log));
        $this->assertSame('present_on_time', AttendanceRecord::firstOrFail()->status);
    }

    public function test_on_logs_one_line_per_attempt_with_durations_only_and_same_outcome(): void
    {
        Setting::put('perf_timing_enabled', true);
        $user = $this->employee();
        $this->actingAs($user)->get('/attendance')->assertSee('name="client_timing"', false);

        $response = $this->scan($user, ['client_timing' => json_encode([
            'models_ready' => 1200, 'tap' => 3400.6, 'burst_done' => 4800, 'face_done' => 6100, 'submit' => 9000,
            'lat' => 3.1390123, 'selfie' => 'x', 'tap_extra' => 1,
        ])]);

        // Verification is unchanged.
        $this->assertSame('present_on_time', AttendanceRecord::firstOrFail()->status);
        $attempt = AttendanceAttempt::firstOrFail();
        $this->assertSame('face_verified', $attempt->face_result);

        $header = $response->headers->get('Server-Timing');
        foreach (['state', 'location', 'sanitize', 'replay', 'compare', 'liveness', 'transaction', 'db', 'total'] as $stage) {
            $this->assertMatchesRegularExpression('/(^|, )'.$stage.';dur=[\d.]+/', $header, $stage);
        }

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($this->log))));
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('attendance.timing', $lines[0]);
        $start = strpos($lines[0], '{');
        $context = json_decode(substr($lines[0], $start, strrpos($lines[0], '}') - $start + 1), true);
        $this->assertSame(['attempt_id', 'total_ms', 'request_ms', 'stages_ms', 'queries', 'db_ms', 'slowest_query_ms',
            'slowest_query', 'client_ms'], array_keys($context));
        $this->assertSame($attempt->id, $context['attempt_id']);
        $this->assertGreaterThan(0, $context['queries']);
        $this->assertSame(['models_ready' => 1200, 'tap' => 3400, 'burst_done' => 4800, 'face_done' => 6100, 'submit' => 9000],
            $context['client_ms']);

        // No personal data, coordinates or file paths (the keys above already exclude scores and face codes).
        // The SQL may hold literals such as strftime('%Y-%m-%d', ...), but never bound values.
        $this->assertStringNotContainsString($user->email, $lines[0]);
        $this->assertStringNotContainsString($user->name, $lines[0]);
        $this->assertStringNotContainsString('3.139', $lines[0]);
        $this->assertStringNotContainsString('101.68', $lines[0]);
        $this->assertStringNotContainsString('face/selfies', $lines[0]);
    }

    public function test_attempts_returned_early_in_the_transaction_are_logged_too(): void
    {
        Setting::put('perf_timing_enabled', true);
        $user = $this->employee();

        $this->scan($user, ['gps_readings' => $this->gpsAt(1, 50)]); // weak GPS: retry_low_accuracy, no attempt_id in result

        $this->assertSame('retry_low_accuracy', AttendanceAttempt::firstOrFail()->final_result);
        $this->assertStringContainsString('"attempt_id":'.AttendanceAttempt::firstOrFail()->id, (string) file_get_contents($this->log));
    }

    public function test_client_marks_keep_only_whitelisted_numbers(): void
    {
        $this->assertSame([], PerfTimer::clientMarks(null));
        $this->assertSame([], PerfTimer::clientMarks('not json'));
        $this->assertSame(['tap' => 0, 'submit' => 86_400_000],
            PerfTimer::clientMarks('{"tap":-5,"submit":1e12,"face_done":"abc","other":7}'));
    }

    public function test_perf_channel_is_redacted(): void
    {
        $this->assertContains(RedactSensitiveData::class, (require config_path('logging.php'))['channels']['perf']['tap']);
    }

    public function test_attempt_id_indexes_exist(): void
    {
        foreach (['attendance_records', 'face_verifications', 'liveness_checks', 'gps_readings'] as $table) {
            $this->assertTrue(Schema::hasIndex($table, ['attempt_id']), $table);
        }
    }
}
