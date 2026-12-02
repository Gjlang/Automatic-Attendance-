<?php

namespace Tests\Feature;

use App\Jobs\RetryFaceVerification;
use App\Models\AccessLog;
use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\FaceProfile;
use App\Models\FaceVerification;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Face\FakeFaceVerifier;
use App\Services\Face\FaceServiceUnavailable;
use App\Services\Face\HttpFaceVerifier;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use LogicException;
use Tests\Concerns\InteractsWithFace;
use Tests\Concerns\InteractsWithGps;
use Tests\TestCase;

class FaceVerificationTest extends TestCase
{
    use InteractsWithFace, InteractsWithGps, RefreshDatabase;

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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(bool $registered = true, string $role = 'Employee'): User
    {
        $user = User::factory()->create()->assignRole($role);

        return $registered ? $this->registerFace($user, 640) : $user;
    }

    private function scan(User $user, array $data = [], ?string $token = null)
    {
        $request = $this->actingAs($user)
            ->withSession(['attendance_nonce' => ['value' => 'n', 'expires_at' => now()->addMinutes(2)->timestamp]]);
        if ($token) {
            $request = $request->withCookie(config('attendance.device_cookie'), $token);
        }

        return $request->post('/attendance', ['nonce' => 'n'] + $data + $this->goodGps());
    }

    private function lastAttempt(): AttendanceAttempt
    {
        return AttendanceAttempt::latest('id')->firstOrFail();
    }

    // ---------- fake driver ----------

    public function test_fake_driver_cases(): void
    {
        $fake = new FakeFaceVerifier;
        $stored = $fake->embed(($a = $this->selfie(640))->getRealPath())->embedding;

        $match = $fake->compare($stored, ($b = $this->selfie(640))->getRealPath());
        $this->assertTrue($match->matched);
        $this->assertSame(1.0, $match->score);

        $this->assertFalse($fake->compare($stored, ($c = $this->selfie(641))->getRealPath())->matched);
        $this->assertSame(0, $fake->compare($stored, ($d = $this->selfie(640, 11))->getRealPath())->faceCount);
        $this->assertSame(2, $fake->compare($stored, ($e = $this->selfie(640, 12))->getRealPath())->faceCount);
        $this->assertLessThan(0.5, $fake->compare($stored, ($f = $this->selfie(640, 13))->getRealPath())->quality);

        $this->expectException(FaceServiceUnavailable::class);
        $fake->compare($stored, ($g = $this->selfie(640, 14))->getRealPath());
    }

    // ---------- attendance flow ----------

    public function test_matching_face_checks_in_and_stores_the_selfie_privately(): void
    {
        $user = $this->employee();

        $this->scan($user, ['selfie' => $this->selfie(640)]);

        $this->assertSame('present_on_time', AttendanceRecord::firstOrFail()->status);
        $check = FaceVerification::firstOrFail();
        $this->assertSame('face_verified', $check->match_result);
        $this->assertSame(1.0, $check->match_score);
        $this->assertStringStartsWith('face/selfies/2026/12/', $check->selfie_path);
        Storage::disk(config('attendance.face.disk'))->assertExists($check->selfie_path);
        $this->assertSame('gps_face_liveness', $this->lastAttempt()->flags['verification']);
    }

    public function test_mismatch_is_rejected_for_hr_review_not_absent(): void
    {
        $user = $this->employee();

        $this->scan($user, ['selfie' => $this->selfie(641)])->assertSessionHas('attendance_flash.kind', 'rejected');

        $record = AttendanceRecord::firstOrFail();
        $this->assertSame('rejected', $record->status);
        $this->assertTrue($record->needs_review);
        $this->assertStringContainsString('Face does not match', $record->review_reason);
        $this->assertSame('rejected_face_mismatch', $this->lastAttempt()->final_result);
        $this->assertSame('pending_review', AttendanceDay::firstOrFail()->day_status);
    }

    public function test_unclear_selfie_asks_to_retry_then_goes_pending(): void
    {
        $user = $this->employee();

        $this->scan($user, ['selfie' => $this->selfie(640, 11)])
            ->assertSessionHas('attendance_flash.message', fn ($m) => str_contains($m, 'No face found') && str_contains($m, 'try 1 of 3'));
        $this->scan($user, ['selfie' => $this->selfie(640, 12)])
            ->assertSessionHas('attendance_flash.message', fn ($m) => str_contains($m, 'More than one face'));
        $this->assertSame(0, AttendanceRecord::count());

        $this->scan($user, ['selfie' => $this->selfie(640, 13)])->assertSessionHas('attendance_flash.kind', 'pending');

        $this->assertSame('pending_verification', AttendanceRecord::firstOrFail()->status);
        $this->assertSame('pending_face_unclear', $this->lastAttempt()->final_result);
    }

    public function test_camera_unavailable_is_pending(): void
    {
        $this->scan($this->employee(), ['camera_error' => 'denied']);

        $this->assertSame('pending_verification', AttendanceRecord::firstOrFail()->status);
        $this->assertSame('pending_camera_unavailable', $this->lastAttempt()->final_result);
    }

    public function test_gps_rejection_wins_over_a_good_face(): void
    {
        $this->scan($this->employee(), ['selfie' => $this->selfie(640), 'gps_readings' => $this->gpsAt(100)]);

        $this->assertSame('rejected_outside_radius', $this->lastAttempt()->final_result);
        $this->assertSame('face_verified', FaceVerification::firstOrFail()->match_result);
    }

    public function test_face_is_not_checked_when_gps_asks_for_a_retry(): void
    {
        $this->scan($this->employee(), ['selfie' => $this->selfie(640), 'gps_readings' => $this->gpsAt(1, 40)]);

        $this->assertSame('retry_low_accuracy', $this->lastAttempt()->final_result);
        $this->assertSame(0, FaceVerification::count());
    }

    public function test_check_out_in_gps_only_mode_skips_the_face(): void
    {
        Setting::put('checkout_verification_mode', 'gps_only');
        $user = $this->employee();
        $token = $this->scan($user, ['selfie' => $this->selfie(640)])->getCookie(config('attendance.device_cookie'))->getValue();

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scan($user, [], $token); // no selfie at all

        $this->assertSame('checked_out', AttendanceDay::firstOrFail()->checkOut->status);
        $this->assertSame(1, FaceVerification::count());
    }

    public function test_check_out_in_full_mode_needs_the_face(): void
    {
        $user = $this->employee();
        $token = $this->scan($user, ['selfie' => $this->selfie(640)])->getCookie(config('attendance.device_cookie'))->getValue();

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scan($user, ['selfie' => $this->selfie(700)], $token);

        $this->assertSame('rejected_face_mismatch', $this->lastAttempt()->final_result);
        $this->assertSame('open', AttendanceDay::firstOrFail()->status);
    }

    // ---------- outage ----------

    public function test_face_service_outage_is_pending_never_rejected_and_queues_a_retry(): void
    {
        Queue::fake();
        $user = $this->employee();

        $this->scan($user, ['selfie' => $this->selfie(640, 14)])
            ->assertSessionHas('attendance_flash.verify_attempt', $this->lastAttempt()->id);

        $record = AttendanceRecord::firstOrFail();
        $this->assertSame('pending_verification', $record->status);
        $this->assertSame('pending_face_service_unavailable', $this->lastAttempt()->final_result);
        $this->assertSame('open', AttendanceDay::firstOrFail()->status);
        Queue::assertPushed(RetryFaceVerification::class, fn ($job) => $job->attemptId === $this->lastAttempt()->id);

        $this->actingAs($user)->getJson('/attendance/attempts/'.$this->lastAttempt()->id.'/status')
            ->assertJson(['done' => false]);
    }

    public function test_retry_after_the_service_is_back_upgrades_the_record(): void
    {
        Queue::fake();
        $user = $this->employee();
        $this->scan($user, ['selfie' => $this->selfie(640, 14)]);
        $attempt = $this->lastAttempt();

        // The service is back. The fake driver reads the stored selfie (640x480 after swapping the file).
        $path = FaceVerification::firstOrFail()->selfie_path;
        $good = $this->selfie(640);
        Storage::disk(config('attendance.face.disk'))->put($path, file_get_contents($good->getRealPath()));
        Carbon::setTestNow('2026-12-02 08:56:00');
        app()->call([new RetryFaceVerification($attempt->id), 'handle']);

        $record = AttendanceRecord::firstOrFail();
        $this->assertSame('present_on_time', $record->status); // judged at the original scan time 08:55
        $this->assertFalse($record->needs_review);
        $this->assertSame('present', AttendanceDay::firstOrFail()->day_status);
        $this->assertSame(2, FaceVerification::count()); // both checks kept
        $this->assertTrue(AuditLog::where('action', 'attendance.verification_retry_result')->exists());

        $this->actingAs($user)->getJson('/attendance/attempts/'.$attempt->id.'/status')->assertJson(['done' => true]);
    }

    public function test_attempt_status_is_only_visible_to_its_owner(): void
    {
        Queue::fake();
        $this->scan($this->employee(), ['selfie' => $this->selfie(640, 14)]);

        $this->actingAs($this->employee())->getJson('/attendance/attempts/'.$this->lastAttempt()->id.'/status')->assertNotFound();
    }

    // ---------- http driver ----------

    public function test_http_driver_sends_the_shared_secret_and_maps_errors_to_unavailable(): void
    {
        config(['attendance.face.http.url' => 'http://face.internal', 'attendance.face.http.secret' => 's3cret']);
        Http::fake([
            'face.internal/compare' => Http::response(['score' => 0.81, 'face_count' => 1, 'quality' => 0.9, 'model_version' => 'buffalo_l']),
            'face.internal/embed' => Http::response([], 500),
        ]);
        $driver = new HttpFaceVerifier;
        $image = $this->selfie();

        $match = $driver->compare([0.1, 0.2], $image->getRealPath());
        $this->assertTrue($match->matched);
        $this->assertSame('buffalo_l', $match->modelVersion);
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('X-Shared-Secret', 's3cret') && str_ends_with($r->url(), '/compare'));

        $this->expectException(FaceServiceUnavailable::class);
        $driver->embed($image->getRealPath());
    }

    public function test_http_driver_connection_failure_makes_the_scan_pending(): void
    {
        Queue::fake();
        config(['attendance.face.driver' => 'http', 'attendance.face.http.url' => 'http://face.internal']);
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('down'));

        $this->scan($this->employee(), ['selfie' => $this->selfie()]);

        $this->assertSame('pending_face_service_unavailable', $this->lastAttempt()->final_result);
        $this->assertSame('pending_verification', AttendanceRecord::firstOrFail()->status);
    }

    // ---------- consent and registration ----------

    public function test_attendance_redirects_to_consent_then_registration(): void
    {
        $user = $this->employee(registered: false);

        $this->actingAs($user)->get('/attendance')->assertRedirect('/face/consent');
        $this->actingAs($user)->get('/face/register')->assertRedirect('/face/consent');
        $this->actingAs($user)->post('/attendance', ['nonce' => 'x'])->assertRedirect('/face/consent');
        $this->assertSame(0, AttendanceAttempt::count());

        $this->actingAs($user)->post('/face/consent')->assertSessionHasErrors('read_notice');
        $this->actingAs($user)->post('/face/consent', ['read_notice' => 1])->assertRedirect('/face/register');
        $this->assertSame(config('attendance.face.consent_version'), $user->fresh()->consent_version);
        $this->assertTrue(AuditLog::where('action', 'face.consent_accepted')->exists());

        $this->actingAs($user->fresh())->get('/attendance')->assertRedirect('/face/register');
    }

    public function test_registration_is_blocked_without_consent(): void
    {
        $user = $this->employee(registered: false);

        $this->actingAs($user)->post('/face/register', ['frames' => [$this->selfie()]])->assertSessionHasErrors('frames');

        $this->assertSame(0, FaceProfile::count());
    }

    public function test_registration_keeps_the_best_frame_and_encrypts_the_embedding(): void
    {
        $user = $this->employee(registered: false);
        $user->forceFill(['consent_accepted_at' => now(), 'consent_version' => config('attendance.face.consent_version')])->save();

        $this->actingAs($user)->post('/face/register', [
            'frames' => [$this->selfie(640, 13), $this->selfie(640), $this->selfie(640, 11)], // blurry, good, no face
        ])->assertRedirect('/attendance');

        $profile = FaceProfile::firstOrFail();
        $this->assertSame(0.95, $profile->quality);
        $this->assertNotNull($user->fresh()->face_registered_at);
        Storage::disk(config('attendance.face.disk'))->assertExists($profile->registration_photo_path);

        // Raw column holds ciphertext, not the vector.
        $raw = DB::table('face_profiles')->value('embedding_encrypted');
        $this->assertStringNotContainsString('[1', $raw);
        $this->assertStringNotContainsString('0,0', $raw);
        $this->assertEquals(1, $profile->embedding_encrypted[0]); // decrypted in the app
        $this->assertArrayNotHasKey('embedding_encrypted', $profile->toArray());

        // Audit log never contains the embedding.
        $this->assertStringNotContainsString('embedding', json_encode(AuditLog::where('action', 'face.registered')->firstOrFail()->new_values));
    }

    public function test_registration_needs_one_clear_face(): void
    {
        $user = $this->employee(registered: false);
        $user->forceFill(['consent_accepted_at' => now(), 'consent_version' => config('attendance.face.consent_version')])->save();

        $this->actingAs($user)->post('/face/register', ['frames' => [$this->selfie(640, 12)]])
            ->assertSessionHasErrors(['frames' => 'More than one face was seen. Make sure only you are in the picture.']);
        $this->assertSame(0, FaceProfile::count());
    }

    public function test_employee_cannot_register_twice(): void
    {
        $user = $this->employee();

        $this->actingAs($user)->post('/face/register', ['frames' => [$this->selfie(700)]])->assertSessionHasErrors('frames');
        $this->assertSame(1, FaceProfile::count());
    }

    public function test_new_consent_version_asks_again(): void
    {
        $user = $this->employee(registered: false);
        $user->forceFill(['consent_accepted_at' => now(), 'consent_version' => 'old'])->save();

        $this->actingAs($user)->get('/face/register')->assertRedirect('/face/consent');
    }

    public function test_hr_reset_needs_a_reason_and_keeps_the_old_profile(): void
    {
        $hr = $this->employee(role: 'HR Admin');
        $user = $this->employee();
        $old = FaceProfile::where('user_id', $user->id)->firstOrFail();

        $this->actingAs($hr)->post("/admin/employees/{$user->id}/face/reset")->assertSessionHasErrors('reason');
        $this->actingAs($hr)->post("/admin/employees/{$user->id}/face/reset", ['reason' => 'New glasses, keeps failing'])->assertRedirect();

        $this->assertNotNull($old->fresh()->replaced_at);
        $this->assertSame('New glasses, keeps failing', $old->fresh()->replaced_reason);
        $this->assertNull($user->fresh()->face_registered_at);
        $this->assertNull($user->fresh()->activeFaceProfile());
        $this->assertTrue(AuditLog::where('action', 'face.registration_reset')->where('reason', 'New glasses, keeps failing')->exists());
        $this->actingAs($user->fresh())->get('/attendance')->assertRedirect('/face/register');

        $this->actingAs($this->employee())->post("/admin/employees/{$user->id}/face/reset", ['reason' => 'x'])->assertForbidden();
    }

    // ---------- selfie access ----------

    public function test_photo_route_needs_signature_and_permission_and_logs_every_view(): void
    {
        $this->scan($this->employee(), ['selfie' => $this->selfie(640)]);
        $check = FaceVerification::firstOrFail();
        $signed = URL::temporarySignedRoute('admin.face-photos.show', now()->addMinutes(5), ['verification' => $check->id]);

        $super = $this->employee(role: 'Super Admin');
        $this->actingAs($super)->get("/admin/face-photos/{$check->id}")->assertForbidden(); // unsigned
        $this->actingAs($this->employee(role: 'HR Admin'))->get($signed)->assertForbidden(); // no permission by default
        $this->assertSame(0, AccessLog::where('resource_type', 'attendance_photo')->count());

        $this->actingAs($super)->get($signed)->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->actingAs($super)->get($signed)->assertOk();
        $this->assertSame(2, AccessLog::where('resource_type', 'attendance_photo')->where('resource_id', $check->id)->count());

        Carbon::setTestNow(now()->addMinutes(6));
        $this->actingAs($super)->get($signed)->assertForbidden(); // expired
    }

    public function test_face_verifications_are_append_only(): void
    {
        $this->scan($this->employee(), ['selfie' => $this->selfie(640)]);

        $this->expectException(LogicException::class);
        FaceVerification::firstOrFail()->update(['match_score' => 0.1]);
    }

    // ---------- admin tools ----------

    public function test_face_test_tool_is_super_admin_only_and_never_shows_the_embedding(): void
    {
        $this->actingAs($this->employee(role: 'HR Admin'))->get('/admin/face-test')->assertForbidden();

        $this->actingAs($this->employee(role: 'Super Admin'))->post('/admin/face-test', ['image' => $this->selfie(640)])
            ->assertOk()
            ->assertSee('Faces found')
            ->assertSee('values hidden')
            ->assertDontSee('1.0,0');
        $this->assertTrue(AccessLog::where('resource_type', 'face_test_tool')->exists());
    }

    public function test_settings_show_face_driver_status(): void
    {
        $this->actingAs($this->employee(role: 'Super Admin'))->get('/admin/settings')
            ->assertOk()->assertSee('Driver')->assertSee('fake');
    }
}
