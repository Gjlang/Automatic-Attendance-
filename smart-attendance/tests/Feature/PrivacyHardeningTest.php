<?php

namespace Tests\Feature;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\CorrectionRequest;
use App\Models\FaceProfile;
use App\Models\FaceVerification;
use App\Models\GpsReading;
use App\Models\PrivacyRequest;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\SystemAlert;
use App\Services\ImageSanitizer;
use App\Services\RetentionService;
use App\Services\TwoFactorService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PrivacyHardeningTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        $this->disk = config('attendance.face.disk');
        Storage::fake($this->disk);
        Carbon::setTestNow('2026-12-02 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role = 'Employee', array $attrs = []): User
    {
        return User::factory()->create($attrs)->assignRole($role);
    }

    /** An attempt on $date with a stored selfie, a GPS reading and a day/record. */
    private function history(User $user, string $date, bool $needsReview = false): array
    {
        Storage::disk($this->disk)->put($path = "face/selfies/old-{$user->id}-{$date}.jpg", 'jpeg');
        $attempt = AttendanceAttempt::create(['user_id' => $user->id, 'nonce' => 'n', 'type' => 'in', 'server_time' => "$date 08:55:00", 'final_result' => 'present_on_time']);
        $face = FaceVerification::create(['attempt_id' => $attempt->id, 'selfie_path' => $path, 'match_result' => 'face_verified', 'created_at' => "$date 08:55:00"]);
        GpsReading::create(['attempt_id' => $attempt->id, 'latitude' => 3.139, 'longitude' => 101.6869, 'accuracy_m' => 4, 'created_at' => "$date 08:55:00"]);
        $day = AttendanceDay::create(['user_id' => $user->id, 'work_date' => $date, 'opened_at' => "$date 08:55:00", 'status' => 'closed', 'day_status' => 'present']);
        AttendanceRecord::create(['user_id' => $user->id, 'attendance_day_id' => $day->id, 'attempt_id' => $attempt->id, 'type' => 'in',
            'server_time' => "$date 08:55:00", 'status' => $needsReview ? 'rejected' : 'present_on_time', 'needs_review' => $needsReview]);

        return compact('attempt', 'face', 'day', 'path');
    }

    private function profile(User $user): FaceProfile
    {
        Storage::disk($this->disk)->put($photo = "face/registrations/{$user->id}.jpg", 'jpeg');
        $user->forceFill(['face_registered_at' => now()])->save();

        return FaceProfile::create(['user_id' => $user->id, 'embedding_encrypted' => [0.1, 0.2, 0.3], 'model_version' => 'm', 'registration_photo_path' => $photo]);
    }

    // ---------- retention purge ----------

    public function test_purge_dry_run_changes_nothing_and_real_run_deletes_expired_data(): void
    {
        $user = $this->user();
        $old = $this->history($user, '2025-06-02');          // 18 months old
        $recent = $this->history($user, '2026-11-30');       // 2 days old

        $dry = app(RetentionService::class)->purge(dryRun: true);
        $this->assertSame(1, $dry['selfies']);
        $this->assertSame(1, $dry['gps_readings']);
        $this->assertSame(1, $dry['attempts']);
        $this->assertSame(0, $dry['attendance_days']);       // 7 years not reached
        Storage::disk($this->disk)->assertExists($old['path']);
        $this->assertSame(2, AttendanceAttempt::count());
        $this->assertFalse(AuditLog::where('action', 'privacy.purge')->exists());

        $this->artisan('privacy:purge')->assertSuccessful();

        Storage::disk($this->disk)->assertMissing($old['path']);
        Storage::disk($this->disk)->assertExists($recent['path']);
        $this->assertNull(AttendanceAttempt::find($old['attempt']->id));
        $this->assertNotNull(AttendanceAttempt::find($recent['attempt']->id));
        $this->assertSame(1, GpsReading::count());
        $this->assertNotNull(AttendanceDay::find($old['day']->id)); // attendance kept (own, longer retention)
        $this->assertSame(1, AuditLog::where('action', 'privacy.purge')->firstOrFail()->new_values['attempts']);
    }

    public function test_legal_hold_and_pending_reviews_are_never_purged(): void
    {
        $held = $this->user();
        $reviewed = $this->user();
        $corrected = $this->user();
        $h = $this->history($held, '2025-01-06');
        $r = $this->history($reviewed, '2025-01-06', needsReview: true);
        $c = $this->history($corrected, '2018-01-08'); // older than the 7-year attendance retention
        CorrectionRequest::create(['user_id' => $corrected->id, 'work_date' => '2018-01-08', 'requested_change' => ['check_in' => '08:50'], 'reason' => 'x']);
        app(RetentionService::class)->setLegalHold($held, true, 'Labour court case 12/2026');

        app(RetentionService::class)->purge();

        Storage::disk($this->disk)->assertExists($h['path']);                 // legal hold
        $this->assertNotNull(AttendanceAttempt::find($h['attempt']->id));
        Storage::disk($this->disk)->assertExists($r['path']);                 // waiting for HR review
        $this->assertNotNull(AttendanceAttempt::find($r['attempt']->id));
        $this->assertNotNull(AttendanceDay::find($c['day']->id));             // pending correction protects the day
        $this->assertTrue(AuditLog::where('action', 'privacy.legal_hold_set')->where('reason', 'Labour court case 12/2026')->exists());
    }

    public function test_replaced_profiles_are_wiped_after_their_period(): void
    {
        $user = $this->user();
        $old = $this->profile($user);
        $old->update(['replaced_at' => now()->subDays(40), 'replaced_reason' => 'new glasses']);
        $current = FaceProfile::create(['user_id' => $user->id, 'embedding_encrypted' => [0.5], 'model_version' => 'm']);

        app(RetentionService::class)->purge();

        $old->refresh();
        $this->assertSame([], $old->embedding_encrypted);
        $this->assertNull($old->registration_photo_path);
        $this->assertNotNull($old->deleted_at);
        Storage::disk($this->disk)->assertMissing("face/registrations/{$user->id}.jpg");
        $this->assertSame([0.5], $current->fresh()->embedding_encrypted);
    }

    // ---------- leaver ----------

    public function test_leaver_biometrics_are_deleted_on_schedule_and_attendance_is_kept(): void
    {
        $user = $this->user();
        $this->profile($user);
        $h = $this->history($user, '2026-11-30');

        $this->actingAs($this->user('HR Admin'))->put("/admin/employees/{$user->id}", ['name' => $user->name, 'email' => $user->email,
            'employee_id' => 'L1', 'status' => 'inactive', 'role' => 'Employee', 'reason' => 'Resigned']);
        $this->assertSame('2027-01-01', $user->fresh()->biometric_delete_after->toDateString()); // +30 days

        Carbon::setTestNow('2026-12-20 12:00:00');
        app(RetentionService::class)->purge();
        $this->assertNull($user->fresh()->biometric_deleted_at); // not yet

        Carbon::setTestNow('2027-01-02 12:00:00');
        app(RetentionService::class)->purge();

        $user->refresh();
        $this->assertNotNull($user->biometric_deleted_at);
        $this->assertNull($user->face_registered_at);
        $this->assertNull($user->activeFaceProfile());
        $this->assertSame([], FaceProfile::where('user_id', $user->id)->first()->embedding_encrypted);
        Storage::disk($this->disk)->assertMissing($h['path']);
        Storage::disk($this->disk)->assertMissing("face/registrations/{$user->id}.jpg");
        $this->assertNotNull(AttendanceDay::find($h['day']->id)); // attendance stays
    }

    public function test_reactivation_cancels_the_scheduled_deletion(): void
    {
        $user = $this->user();
        $user->update(['status' => 'inactive']);
        $this->assertNotNull($user->fresh()->biometric_delete_after);

        $user->update(['status' => 'active']);
        $this->assertNull($user->fresh()->biometric_delete_after);
    }

    public function test_super_admin_can_delete_face_data_now_with_reason_but_not_on_legal_hold(): void
    {
        $user = $this->user();
        $this->profile($user);
        $super = $this->user('Super Admin');

        $this->actingAs($this->user('HR Admin'))->post('/admin/privacy/biometrics/erase', ['user_id' => $user->id, 'reason' => 'asked', 'confirm' => 1])->assertForbidden();
        $this->actingAs($super)->post('/admin/privacy/biometrics/erase', ['user_id' => $user->id, 'reason' => 'Employee withdrew consent'])->assertSessionHasErrors('confirm');

        app(RetentionService::class)->setLegalHold($user, true, 'dispute');
        $this->actingAs($super)->post('/admin/privacy/biometrics/erase', ['user_id' => $user->id, 'reason' => 'Employee withdrew consent', 'confirm' => 1])
            ->assertSessionHasErrors('reason');
        $this->assertNotNull($user->fresh()->activeFaceProfile());

        app(RetentionService::class)->setLegalHold($user, false, 'dispute settled');
        $this->actingAs($super)->post('/admin/privacy/biometrics/erase', ['user_id' => $user->id, 'reason' => 'Employee withdrew consent', 'confirm' => 1])
            ->assertSessionHasNoErrors();
        $this->assertNull($user->fresh()->activeFaceProfile());
        $this->assertTrue(AuditLog::where('action', 'face.biometrics_deleted')->where('reason', 'Employee withdrew consent')->exists());
    }

    // ---------- 2FA ----------

    public function test_totp_matches_the_rfc_6238_test_vectors(): void
    {
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // "12345678901234567890"
        $tfa = app(TwoFactorService::class);

        $this->assertSame('287082', $tfa->code($secret, 59));
        $this->assertSame('081804', $tfa->code($secret, 1111111109));
        $this->assertSame('050471', $tfa->code($secret, 1111111111));
    }

    public function test_admin_roles_must_set_up_and_pass_2fa_employees_do_not(): void
    {
        config(['attendance.security.two_factor_required' => true]);
        $tfa = app(TwoFactorService::class);
        $hr = $this->user('HR Admin');

        $this->actingAs($this->user())->get('/dashboard')->assertOk(); // employee: no 2FA
        $this->actingAs($hr)->get('/admin/attendance')->assertRedirect('/two-factor/setup');

        $this->actingAs($hr)->get('/two-factor/setup')->assertOk()->assertSee('<svg', false);
        $secret = session('2fa_setup_secret');
        $this->actingAs($hr)->post('/two-factor/setup', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->actingAs($hr)->post('/two-factor/setup', ['code' => $tfa->code($secret)])->assertOk()->assertSee('Save your recovery codes');

        $hr->refresh();
        $this->assertNotNull($hr->two_factor_confirmed_at);
        $this->assertCount(8, $hr->two_factor_recovery_codes);
        $this->assertNotSame($secret, $hr->getRawOriginal('two_factor_secret')); // encrypted at rest
        $this->actingAs($hr)->get('/admin/attendance')->assertOk();
        $this->assertTrue(SecurityLog::where('event', '2fa_enabled')->exists());

        // New session: challenge first.
        $this->flushSession();
        $this->actingAs($hr)->get('/admin/attendance')->assertRedirect('/two-factor/challenge');
        $this->actingAs($hr)->post('/two-factor/challenge', ['code' => '123456'])->assertSessionHasErrors('code');
        Carbon::setTestNow(now()->addSeconds(31)); // next step (the setup code cannot be replayed)
        $this->actingAs($hr)->post('/two-factor/challenge', ['code' => $tfa->code($hr->two_factor_secret)])->assertRedirect();
        $this->actingAs($hr)->get('/admin/attendance')->assertOk();
    }

    public function test_recovery_code_works_once_and_a_totp_code_cannot_be_replayed(): void
    {
        config(['attendance.security.two_factor_required' => true]);
        $tfa = app(TwoFactorService::class);
        $super = $this->user('Super Admin');
        $super->forceFill(['two_factor_secret' => $secret = $tfa->newSecret(), 'two_factor_confirmed_at' => now()])->save();
        $codes = $tfa->newRecoveryCodes($super);

        $this->actingAs($super)->post('/two-factor/challenge', ['recovery_code' => strtolower($codes[0])])->assertRedirect();
        $this->assertCount(7, $super->fresh()->two_factor_recovery_codes);
        $this->assertTrue(SecurityLog::where('event', '2fa_recovery_code_used')->exists());

        $this->flushSession();
        $this->actingAs($super)->post('/two-factor/challenge', ['recovery_code' => $codes[0]])->assertSessionHasErrors('code');

        $code = $tfa->code($secret);
        $this->assertTrue($tfa->verify($super, $secret, $code));
        $this->assertFalse($tfa->verify($super, $secret, $code)); // same step again
    }

    // ---------- session timeout, forced change, password history ----------

    public function test_admin_session_times_out_after_idle_minutes_but_employee_session_does_not(): void
    {
        $hr = $this->user('HR Admin');
        $this->actingAs($hr)->get('/dashboard')->assertOk();
        Carbon::setTestNow(now()->addMinutes(31));
        $this->actingAs($hr)->get('/dashboard')->assertRedirect('/login');
        $this->assertTrue(SecurityLog::where('event', 'session_timeout')->where('user_id', $hr->id)->exists());

        $employee = $this->user();
        $this->flushSession();
        $this->actingAs($employee)->get('/dashboard')->assertOk();
        Carbon::setTestNow(now()->addHours(10));
        $this->actingAs($employee)->get('/dashboard')->assertOk();
    }

    public function test_seeded_accounts_must_change_their_password_first(): void
    {
        $user = $this->user('Employee', ['must_change_password' => true]);

        $this->actingAs($user)->get('/attendance')->assertRedirect('/profile');
        $this->actingAs($user)->get('/profile')->assertOk()->assertSee('choose a new password');

        $this->actingAs($user)->put('/password', ['current_password' => 'password', 'password' => 'my-own-new-password',
            'password_confirmation' => 'my-own-new-password'])->assertSessionHasNoErrors();

        $this->assertFalse($user->fresh()->must_change_password);
        $this->actingAs($user->fresh())->get('/dashboard')->assertOk();
    }

    public function test_recent_passwords_cannot_be_reused(): void
    {
        $user = $this->user();
        $change = fn (string $from, string $to) => $this->actingAs($user->fresh())->put('/password',
            ['current_password' => $from, 'password' => $to, 'password_confirmation' => $to]);

        $change('password', 'password')->assertSessionHasErrorsIn('updatePassword', 'password');
        $change('password', 'second-password-1')->assertSessionHasNoErrorsIn('updatePassword');
        $change('second-password-1', 'third-password-22')->assertSessionHasNoErrorsIn('updatePassword');
        $change('third-password-22', 'second-password-1')->assertSessionHasErrorsIn('updatePassword', 'password');
        $change('third-password-22', 'password')->assertSessionHasErrorsIn('updatePassword', 'password'); // still in last 5
    }

    // ---------- access matrix ----------

    public const EXPECTED = [
        'Super Admin' => ['use-attendance', 'view-all-attendance', 'correct-attendance', 'review-attendance', 'view-attendance-photos',
            'view-face-data', 'export-logs', 'manage-settings', 'manage-employees', 'view-reports', 'view-verification-details', 'export-sensitive-logs'],
        'HR Admin' => ['use-attendance', 'view-all-attendance', 'correct-attendance', 'review-attendance', 'export-logs', 'manage-employees',
            'view-reports', 'view-verification-details'],
        'Management' => ['use-attendance', 'view-all-attendance', 'view-reports'],
        'Employee' => ['use-attendance'],
    ];

    public static function cells(): array
    {
        $all = self::EXPECTED['Super Admin'];
        $cases = [];
        foreach (self::EXPECTED as $role => $allowed) {
            foreach ($all as $permission) {
                $cases["{$role} / {$permission}"] = [$role, $permission, in_array($permission, $allowed, true)];
            }
        }

        return $cases;
    }

    #[DataProvider('cells')]
    public function test_access_matrix_cell(string $role, string $permission, bool $expected): void
    {
        $this->assertSame($expected, $this->user($role)->can($permission));
    }

    public function test_access_matrix_page_shows_every_cell_and_is_super_admin_only(): void
    {
        $html = $this->actingAs($this->user('Super Admin'))->get('/admin/access-matrix')->assertOk()->getContent();

        foreach (self::cells() as [$role, $permission, $expected]) {
            $this->assertStringContainsString("data-cell=\"{$role}|{$permission}|".($expected ? 'yes' : 'no').'"', $html);
        }
        foreach (['HR Admin', 'Management', 'Employee'] as $role) {
            $this->actingAs($this->user($role))->get('/admin/access-matrix')->assertForbidden();
        }
    }

    // ---------- log redaction ----------

    public function test_logs_never_contain_biometrics_tokens_or_coordinates(): void
    {
        $file = storage_path('logs/redaction-test.log');
        @unlink($file);
        config(['logging.channels.redaction' => ['driver' => 'single', 'path' => $file, 'tap' => [\App\Logging\RedactSensitiveData::class]]]);

        Log::channel('redaction')->error('Scan failed at 3.1390123, 101.6869456 with [0.1234, 0.2345, 0.3456, 0.4567, 0.5678, 0.6789, 0.7891, 0.8912, 0.9123]', [
            'password' => 'hunter2-secret', 'nonce' => 'NONCE-VALUE-123', 'device_token' => 'tok-abc',
            'embedding' => [0.111, 0.222], 'lat' => 3.1390123, 'lng' => 101.6869456,
            'gps_readings' => '[{"lat":3.13}]', 'user_id' => 42, 'nested' => ['two_factor_secret' => 'JBSWY3DP', 'selfie' => 'face/x.jpg'],
        ]);

        $log = file_get_contents($file);
        foreach (['hunter2-secret', 'NONCE-VALUE-123', 'tok-abc', '0.111', '3.1390123', '101.6869456', '0.9123', 'JBSWY3DP', 'face/x.jpg'] as $secret) {
            $this->assertStringNotContainsString($secret, $log, "Leaked: {$secret}");
        }
        $this->assertStringContainsString('[redacted]', $log);
        $this->assertStringContainsString('[coordinates]', $log);
        $this->assertStringContainsString('"user_id":42', $log); // harmless context stays
        @unlink($file);
    }

    public function test_app_log_channels_use_the_redaction_tap(): void
    {
        foreach (['single', 'daily', 'stderr'] as $channel) {
            $this->assertContains(\App\Logging\RedactSensitiveData::class, config("logging.channels.{$channel}.tap"));
        }
    }

    // ---------- privacy page and requests ----------

    public function test_employee_privacy_page_download_and_requests(): void
    {
        $user = $this->user();
        $this->profile($user);
        $this->history($user, '2026-11-30');

        $this->actingAs($user)->get('/privacy')->assertOk()->assertSee('90 days')->assertSee('Download my data')->assertSee('Nobody');

        $response = $this->actingAs($user)->get('/privacy/my-data')->assertOk();
        $this->assertStringContainsString('my-data', (string) $response->headers->get('content-disposition'));
        $this->assertTrue(\App\Models\AccessLog::where('resource_type', 'own_data')->where('resource_id', $user->id)->exists());

        $this->actingAs($user)->post('/privacy/requests', ['type' => 'access', 'details' => 'Please send me all my GPS data.'])->assertSessionHasNoErrors();
        $req = PrivacyRequest::firstOrFail();
        $this->assertSame('2026-12-23', $req->due_date->toDateString());

        $super = $this->user('Super Admin');
        $this->actingAs($this->user('HR Admin'))->get('/admin/privacy')->assertForbidden();
        $this->actingAs($super)->get('/admin/privacy')->assertOk()->assertSee('Please send me all my GPS data.');
        $this->actingAs($super)->post("/admin/privacy/requests/{$req->id}/respond", ['status' => 'completed', 'response' => 'Sent by email on 3 Dec.']);
        $this->assertSame('completed', $req->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'privacy.request_updated')->exists());

        Carbon::setTestNow('2027-01-10');
        $late = PrivacyRequest::create(['user_id' => $user->id, 'type' => 'deletion', 'details' => 'Delete my selfies please', 'status' => 'open', 'due_date' => '2027-01-05']);
        $this->assertTrue($late->isOverdue());
    }

    // ---------- images, headers, health, alerts, checks ----------

    public function test_stored_photos_are_re_encoded_without_exif(): void
    {
        $img = imagecreatetruecolor(64, 48);
        ob_start();
        imagejpeg($img);
        $jpeg = (string) ob_get_clean();
        $withExif = substr($jpeg, 0, 2)."\xFF\xE1\x00\x10Exif\x00\x00MM\x00\x2A\x00\x00\x00\x08".substr($jpeg, 2);

        $path = app(ImageSanitizer::class)->store(UploadedFile::fake()->createWithContent('p.jpg', $withExif), 'face/selfies');

        $stored = Storage::disk($this->disk)->get($path);
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertSame([64, 48], array_slice(getimagesizefromstring($stored), 0, 2));
        $this->assertMatchesRegularExpression('#^face/selfies/[A-Za-z0-9]{40}\.jpg$#', $path);
    }

    public function test_oversized_images_are_refused_before_decoding(): void
    {
        config(['attendance.security.max_image_pixels' => 100]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(ImageSanitizer::class)->store(UploadedFile::fake()->image('big.jpg', 20, 20), 'face/selfies');
    }

    public function test_json_responses_get_an_enforced_csp_and_no_cors_headers(): void
    {
        $response = $this->withHeader('Origin', 'https://evil.example')->get('/manifest.webmanifest');

        $this->assertStringContainsString("default-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
        $this->get('/login')->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
    }

    public function test_health_endpoint_reports_ok_and_failing_dependencies(): void
    {
        $this->getJson('/health')->assertOk()->assertJson(['status' => 'ok', 'checks' => ['database' => true, 'face_service' => true]]);

        config(['attendance.face.driver' => 'managed']); // stub: never healthy
        $this->getJson('/health')->assertStatus(503)->assertJson(['status' => 'degraded', 'checks' => ['face_service' => false]]);
    }

    public function test_face_service_outage_and_recovery_alert_super_admins_once(): void
    {
        Notification::fake();
        Cache::flush();
        $super = $this->user('Super Admin');
        config(['attendance.face.driver' => 'managed']);

        $this->artisan('attendance:check-services')->assertSuccessful();
        $this->artisan('attendance:check-services')->assertSuccessful();
        Notification::assertSentToTimes($super, SystemAlert::class, 1);

        config(['attendance.face.driver' => 'fake']);
        $this->artisan('attendance:check-services')->assertSuccessful();
        Notification::assertSentToTimes($super, SystemAlert::class, 2);
        Notification::assertNotSentTo($this->user('HR Admin'), SystemAlert::class);
    }

    public function test_security_check_fails_on_unsafe_settings(): void
    {
        config(['app.debug' => true]);
        $this->artisan('attendance:security-check')->assertFailed();
    }
}
