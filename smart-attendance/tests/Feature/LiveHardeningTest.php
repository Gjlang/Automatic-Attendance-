<?php

namespace Tests\Feature;

use App\Logging\RedactSensitiveData;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class LiveHardeningTest extends TestCase
{
    use RefreshDatabase;

    /** Fake embedding: deterministic, 6 decimals, mixed signs. Never a real face. */
    private function fakeVector(int $size): array
    {
        return array_map(fn ($i) => round(sin($i * 1.37) * 0.3 + ($i % 2 ? 0.000017 : -0.000023), 6), range(1, $size));
    }

    private function assertNoVectorValues(array $vector, string $text): void
    {
        foreach ($vector as $v) {
            $this->assertStringNotContainsString(rtrim(sprintf('%.6f', abs($v)), '0'), $text, 'Embedding fragment leaked');
        }
    }

    // ---------- 1. redaction ----------

    public static function vectorSizes(): array
    {
        return ['128 floats (face-api)' => [128], '512 floats (insightface)' => [512]];
    }

    /** @dataProvider vectorSizes */
    public function test_vectors_in_messages_are_redacted_in_every_format(int $size): void
    {
        $v = $this->fakeVector($size);
        $formats = [
            'json' => json_encode($v),
            'spaces' => '['.implode(', ', $v).']',
            'loose' => '[ '.implode(' ,  ', $v).' ]',
            'bare' => implode(',', $v),
        ];

        foreach ($formats as $name => $text) {
            $out = RedactSensitiveData::redactText("descriptor {$text} at 3.1390123, 101.6869456");
            $this->assertNoVectorValues($v, $out);
            $this->assertStringContainsString('[vector]', $out, $name);
            $this->assertStringContainsString('[coordinates]', $out, $name);
            $this->assertStringNotContainsString('101.6869456', $out, $name);
        }
    }

    /** @dataProvider vectorSizes */
    public function test_vectors_nested_in_context_are_redacted_whatever_the_key(int $size): void
    {
        $v = $this->fakeVector($size);
        $file = storage_path('logs/live-hardening-test.log');
        @unlink($file);
        config(['logging.channels.redaction' => ['driver' => 'single', 'path' => $file, 'tap' => [RedactSensitiveData::class]]]);

        Log::channel('redaction')->warning('Face check', [
            'data' => ['face' => $v, 'deeper' => ['payload' => json_encode($v)]],
            'as_text' => 'got '.implode(', ', $v),
            'ids' => [1, 2, 3, 4, 5, 6, 7, 8, 9, 10],
            'user_id' => 7,
        ]);

        $log = file_get_contents($file);
        @unlink($file);
        $this->assertNoVectorValues($v, $log);
        $this->assertSame(3, substr_count($log, '[vector]'));
        $this->assertStringContainsString('"ids":[1,2,3,4,5,6,7,8,9,10]', $log); // whole-number lists are not biometric
        $this->assertStringContainsString('"user_id":7', $log);
    }

    public function test_short_lists_and_exponent_floats(): void
    {
        $this->assertSame('scores 0.5, 0.7', RedactSensitiveData::redactText('scores 0.5, 0.7'));
        $out = RedactSensitiveData::redactText('[1.0E-5, -2.5e-3, 0.1, 0.2, 0.3, 0.4, 0.5, 0.6]');
        $this->assertSame('[vector]', $out);
    }

    public function test_fragments_left_by_the_old_redaction_are_detected(): void
    {
        // What the old pattern left of a 9-float vector: four pairs eaten as coordinates, one float behind.
        $old = 'with [[coordinates], [coordinates], [coordinates], [coordinates], 0.9123]';
        $out = RedactSensitiveData::redactVectors($old, $count);
        $this->assertSame(1, $count);
        $this->assertStringNotContainsString('0.9123', $out);

        RedactSensitiveData::redactVectors('Scan at [coordinates] ok', $count);
        $this->assertSame(0, $count);
    }

    // ---------- 2. logs:scrub ----------

    private function useTempStorage(): string
    {
        $dir = sys_get_temp_dir().'/scrub-test-'.uniqid();
        File::ensureDirectoryExists($dir.'/logs');
        $this->app->useStoragePath($dir);

        return $dir.'/logs';
    }

    public function test_scrub_is_a_dry_run_by_default_and_never_prints_the_match(): void
    {
        $logs = $this->useTempStorage();
        $v = $this->fakeVector(128);
        $leaky = "[2026-12-01 08:00:00] production.ERROR: descriptor ".json_encode($v)."\n"
            ."[2026-12-01 08:00:01] production.INFO: ok {\"user_id\":3}\n"
            ."[2026-12-01 08:00:02] production.ERROR: old [[coordinates], [coordinates], [coordinates], [coordinates], 0.9123]\n";
        file_put_contents("{$logs}/laravel.log", $leaky);
        file_put_contents("{$logs}/clean.log", "[2026-12-01] production.INFO: nothing here\n");

        Artisan::call('logs:scrub');
        $output = Artisan::output();

        $this->assertSame($leaky, file_get_contents("{$logs}/laravel.log"), 'dry run must not change the file');
        $this->assertFileDoesNotExist("{$logs}/laravel.log.bak");
        $this->assertMatchesRegularExpression('/laravel\.log\s*\|\s*2\s*\|\s*would redact/', $output);
        $this->assertMatchesRegularExpression('/clean\.log\s*\|\s*0\s*\|\s*clean/', $output);
        $this->assertNoVectorValues($v, $output);
        $this->assertStringNotContainsString('0.9123', $output);
        File::deleteDirectory(dirname($logs));
    }

    public function test_scrub_apply_backs_up_then_redacts(): void
    {
        $logs = $this->useTempStorage();
        $v = $this->fakeVector(512);
        $leaky = 'line one '.implode(', ', $v)."\nline two {\"user_id\":3}\n";
        file_put_contents("{$logs}/laravel.log", $leaky);

        $this->artisan('logs:scrub', ['--apply' => true])->assertSuccessful();

        $this->assertSame($leaky, file_get_contents("{$logs}/laravel.log.bak"), 'backup is the untouched original');
        $after = file_get_contents("{$logs}/laravel.log");
        $this->assertNoVectorValues($v, $after);
        $this->assertSame("line one [vector]\nline two {\"user_id\":3}\n", $after);

        // A second run finds nothing left.
        Artisan::call('logs:scrub');
        $this->assertMatchesRegularExpression('/laravel\.log\s*\|\s*0\s*\|\s*clean/', Artisan::output());
        File::deleteDirectory(dirname($logs));
    }

    public function test_scrub_apply_never_overwrites_an_existing_backup(): void
    {
        $logs = $this->useTempStorage();
        $leaky = 'x '.json_encode($this->fakeVector(128))."\n";
        file_put_contents("{$logs}/laravel.log", $leaky);
        file_put_contents("{$logs}/laravel.log.bak", 'earlier backup');

        $this->artisan('logs:scrub', ['--apply' => true])->assertFailed();

        $this->assertSame('earlier backup', file_get_contents("{$logs}/laravel.log.bak"));
        $this->assertSame($leaky, file_get_contents("{$logs}/laravel.log"), 'skipped file stays untouched');
        File::deleteDirectory(dirname($logs));
    }

    // ---------- 4. settings cache ----------

    public function test_settings_are_loaded_in_one_query_per_request(): void
    {
        Setting::put('gps_radius_m', 99);
        Setting::put('face_match_threshold', 0.6);
        $this->app->forgetInstance(Setting::CACHE);

        DB::enableQueryLog();
        $values = [Setting::get('gps_radius_m'), Setting::get('face_match_threshold'), Setting::get('face_min_quality'), Setting::get('gps_radius_m')];
        $queries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], '"settings"'))->count();

        $this->assertSame([99, 0.6, 0.5, 99], $values); // face_min_quality falls back to config defaults
        $this->assertSame(1, $queries);
    }

    public function test_put_is_visible_immediately(): void
    {
        $this->assertSame(150, Setting::get('gps_radius_m')); // default, and now cached
        Setting::put('gps_radius_m', 42);
        $this->assertSame(42, Setting::get('gps_radius_m'));
        Setting::where('key', 'gps_radius_m')->first()->delete();
        $this->assertSame(150, Setting::get('gps_radius_m'));
    }

    public function test_queue_jobs_in_the_same_process_never_see_stale_values(): void
    {
        config(['queue.default' => 'database']);
        Setting::put('gps_radius_m', 100);
        $this->assertSame(100, Setting::get('gps_radius_m')); // the worker process has the value cached

        ReadSettingJob::dispatch();
        ReadSettingJob::dispatch();
        // Another process (e.g. an admin web request) changes the setting without going through this process.
        DB::table('settings')->where('key', 'gps_radius_m')->update(['value' => json_encode(250)]);

        Artisan::call('queue:work', ['--once' => true]);
        DB::table('settings')->where('key', 'gps_radius_m')->update(['value' => json_encode(300)]);
        Artisan::call('queue:work', ['--once' => true]);

        $this->assertSame([250, 300], ReadSettingJob::$seen);
    }

    // ---------- 5. SQLite tuning ----------

    public function test_sqlite_pragmas_are_unset_unless_configured(): void
    {
        $sqlite = require config_path('database.php');
        foreach (['busy_timeout', 'journal_mode', 'synchronous'] as $key) {
            $this->assertNull($sqlite['connections']['sqlite'][$key], "{$key} must default to SQLite's own behaviour");
        }
    }

    // ---------- 6. security-check ----------

    public function test_security_check_says_which_env_key_to_change(): void
    {
        config(['app.debug' => true, 'attendance.liveness.driver' => 'fake', 'attendance.face.driver' => 'browser']);
        User::factory()->create(['email' => 'demo@example.com']);

        Artisan::call('attendance:security-check');
        $out = Artisan::output();

        $this->assertStringContainsString('APP_DEBUG=false', $out);
        $this->assertStringContainsString('LIVENESS_DRIVER=http', $out);
        $this->assertStringContainsString('Not an .env key', $out);
        $this->assertStringNotContainsString('FACE_DRIVER=browser (shared', $out, 'passing checks show no fix');
        $this->assertStringContainsString('php artisan config:cache', $out);
    }
}

class ReadSettingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public static array $seen = [];

    public function handle(): void
    {
        self::$seen[] = Setting::get('gps_radius_m');
    }
}
