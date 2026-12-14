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
use App\Services\Face\BrowserFaceVerifier;
use App\Services\Face\FaceServiceUnavailable;
use App\Services\Face\FakeFaceVerifier;
use App\Services\Face\HttpFaceVerifier;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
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
        Http::fake(fn () => throw new ConnectionException('down'));

        $this->scan($this->employee(), ['selfie' => $this->selfie()]);

        $this->assertSame('pending_face_service_unavailable', $this->lastAttempt()->final_result);
        $this->assertSame('pending_verification', AttendanceRecord::firstOrFail()->status);
    }

    public function test_two_face_mismatches_lock_scanning_for_the_day(): void
    {
        $user = $this->employee();

        $this->scan($user, ['selfie' => $this->selfie(641)]);
        $this->scan($user, ['selfie' => $this->selfie(642)]);
        $this->assertSame(2, AttendanceAttempt::count());

        // Third try, even with the right face: refused before any check runs.
        $this->scan($user, ['selfie' => $this->selfie(640)])
            ->assertSessionHas('attendance_flash.kind', 'rejected')
            ->assertSessionHas('attendance_flash.message', fn ($m) => str_contains($m, 'scanning is locked'));
        $this->assertSame(2, AttendanceAttempt::count());
    }

    // ---------- consent and registration ----------

    public function test_attendance_is_blocked_until_hr_registers_the_face(): void
    {
        $user = $this->employee(registered: false);

        $this->actingAs($user)->get('/attendance')->assertForbidden()->assertSee('face photo is not registered');
        $this->actingAs($user)->post('/attendance', ['nonce' => 'x'])->assertForbidden();
        $this->assertSame(0, AttendanceAttempt::count());
    }

    private function newEmployeePayload(array $extra = []): array
    {
        return ['name' => 'New Person', 'email' => 'new@bluedale.test', 'employee_id' => 'E200', 'status' => 'active',
            'role' => 'Employee', 'password' => 'a-long-password-123'] + $extra;
    }

    public function test_hr_registers_the_face_when_creating_the_employee(): void
    {
        $hr = $this->employee(role: 'HR Admin');

        $this->actingAs($hr)->post('/admin/employees', $this->newEmployeePayload())->assertSessionHasErrors('face_photo');
        $this->actingAs($hr)->post('/admin/employees', $this->newEmployeePayload(['face_photo' => $this->selfie(640)]))
            ->assertRedirect('/admin/employees');

        $user = User::where('email', 'new@bluedale.test')->firstOrFail();
        $profile = FaceProfile::where('user_id', $user->id)->firstOrFail();
        $this->assertSame($hr->id, $profile->registered_by);
        $this->assertTrue($user->hasCurrentConsent());
        $this->assertNotNull($user->face_registered_at);
        Storage::disk(config('attendance.face.disk'))->assertExists($profile->registration_photo_path);

        // Raw column holds ciphertext, not the vector; the audit log never contains it.
        $raw = DB::table('face_profiles')->where('id', $profile->id)->value('embedding_encrypted');
        $this->assertStringNotContainsString('0,0', $raw);
        $this->assertArrayNotHasKey('embedding_encrypted', $profile->toArray());
        $this->assertStringNotContainsString('embedding', json_encode(AuditLog::where('action', 'face.registered')->firstOrFail()->new_values));

        $this->flushSession(); // a new sign-in (the session still holds HR's password check)
        $this->actingAs($user)->get('/attendance')->assertOk();
    }

    public function test_an_unusable_face_photo_does_not_create_the_account(): void
    {
        $hr = $this->employee(role: 'HR Admin');

        $this->actingAs($hr)->post('/admin/employees', $this->newEmployeePayload(['face_photo' => $this->selfie(640, 12)]))
            ->assertSessionHasErrors(['face_photo' => 'More than one face was seen. Make sure only you are in the picture.']);

        $this->assertFalse(User::where('email', 'new@bluedale.test')->exists());
    }

    public function test_a_new_face_photo_on_edit_replaces_the_old_profile(): void
    {
        $hr = $this->employee(role: 'HR Admin');
        $user = $this->employee();
        $old = FaceProfile::where('user_id', $user->id)->firstOrFail();

        $this->actingAs($hr)->put("/admin/employees/{$user->id}", [
            'name' => $user->name, 'email' => $user->email, 'employee_id' => $user->employee_id ?? 'E9', 'status' => 'active',
            'role' => 'Employee', 'face_photo' => $this->selfie(700),
        ])->assertSessionHasNoErrors();

        $this->assertNotNull($old->fresh()->replaced_at);
        $this->assertNotSame($old->id, $user->fresh()->activeFaceProfile()->id);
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
        $this->actingAs($user->fresh())->get('/attendance')->assertForbidden();

        $this->actingAs($this->employee())->post("/admin/employees/{$user->id}/face/reset", ['reason' => 'x'])->assertForbidden();
    }

    // ---------- selfie access ----------

    public function test_check_photo_page_shows_the_registered_photo_next_to_each_selfie(): void
    {
        $user = $this->employee();
        $profile = FaceProfile::where('user_id', $user->id)->firstOrFail();
        Storage::disk(config('attendance.face.disk'))->put('face/registrations/r.jpg', 'jpeg');
        $profile->forceFill(['registration_photo_path' => 'face/registrations/r.jpg'])->save();
        $this->scan($user, ['selfie' => $this->selfie(640)]);
        $day = AttendanceDay::firstOrFail();

        $html = $this->actingAs($this->employee(role: 'HR Admin'))->get("/admin/days/{$day->id}/photos")
            ->assertOk()->assertSee('Check-in')->assertSee('Matched')->getContent();
        $this->assertMatchesRegularExpression('#/admin/face-profiles/'.$profile->id.'/photo\?expires=\d+&amp;signature=#', $html);
        $this->assertMatchesRegularExpression('#/admin/face-photos/\d+\?expires=\d+&amp;signature=#', $html);
        $this->assertTrue(AccessLog::where('resource_type', 'photo_comparison')->where('resource_id', $day->id)->exists());

        // The registered photo: signed link + permission, every view logged.
        $signed = URL::temporarySignedRoute('admin.face-profiles.photo', now()->addMinutes(5), ['profile' => $profile->id]);
        $super = $this->employee(role: 'Super Admin');
        $this->actingAs($super)->get("/admin/face-profiles/{$profile->id}/photo")->assertForbidden(); // unsigned
        $this->actingAs($this->employee(role: 'Management'))->get($signed)->assertForbidden();
        $this->actingAs($super)->get($signed)->assertOk()->assertHeader('Cache-Control', 'max-age=0, no-store, private');
        $this->assertTrue(AccessLog::where('resource_type', 'registration_photo')->where('resource_id', $profile->id)->exists());

        $this->actingAs($this->employee(role: 'Management'))->get("/admin/days/{$day->id}/photos")->assertForbidden();
        $this->actingAs($user)->get("/admin/days/{$day->id}/photos")->assertForbidden();
    }

    public function test_check_photos_list_puts_failed_face_checks_first_and_has_a_home_tile(): void
    {
        $ok = $this->employee();
        $ok->forceFill(['name' => 'Aaron OK'])->save();
        $bad = $this->employee();
        $bad->forceFill(['name' => 'Zed Mismatch'])->save();
        $this->scan($ok, ['selfie' => $this->selfie(640)]);
        $this->scan($bad, ['selfie' => $this->selfie(641)]);
        $hr = $this->employee(role: 'HR Admin');

        $this->actingAs($hr)->get('/dashboard')->assertSee('Check photos');
        $this->actingAs($hr)->get('/admin/photos')->assertOk()
            ->assertSeeInOrder(['Zed Mismatch', 'Did not match', 'Aaron OK', 'OK'])
            ->assertSee(route('admin.days.photos', AttendanceDay::where('user_id', $bad->id)->firstOrFail()));
        $this->actingAs($hr)->get('/admin/photos?date=2026-12-01')->assertOk()->assertSee('No scans with a photo on this day.');
        $this->actingAs($hr)->get('/admin/photos?date=yesterday')->assertSessionHasErrors('date');

        $this->actingAs($this->employee(role: 'Management'))->get('/admin/photos')->assertForbidden();
        $this->actingAs($this->employee(role: 'Management'))->get('/dashboard')->assertDontSee('Check photos');
    }

    private function browserFace(User $user, array $code): FaceProfile
    {
        return FaceProfile::create(['user_id' => $user->id, 'embedding_encrypted' => $code,
            'model_version' => BrowserFaceVerifier::MODEL, 'quality' => 0.9]);
    }

    /** 128-number face code with one value set (distance between two codes = difference of those values). */
    private function code(float $value, int $at = 0): array
    {
        $v = array_fill(0, 128, 0.0);
        $v[$at] = $value;

        return $v;
    }

    private function identify(User $admin, array $code, ?int $userId = null, int $count = 1)
    {
        return $this->actingAs($admin)->postJson('/admin/photos/identify', [
            'face_descriptor' => json_encode($code), 'face_count' => $count, 'face_score' => 0.9, 'user_id' => $userId,
        ]);
    }

    public function test_identify_names_the_matching_employee_or_says_unknown_and_logs_each_check(): void
    {
        $gilang = User::factory()->create(['name' => 'Gilang', 'employee_id' => 'BD010'])->assignRole('Employee');
        $mar = User::factory()->create(['name' => 'Mar'])->assignRole('Employee');
        $this->browserFace($gilang, $this->code(0.3));
        $this->browserFace($mar, $this->code(0.9, 7));
        $hr = $this->employee(role: 'HR Admin');

        $this->identify($hr, $this->code(0.32))->assertOk()
            ->assertJson(['result' => 'match', 'name' => 'Gilang', 'employee_id' => 'BD010']);
        $this->identify($hr, $this->code(0.9, 50))->assertJson(['result' => 'unknown', 'name' => null]);

        // "Is this Mar?" with Gilang's face: no.
        $this->identify($hr, $this->code(0.32), $mar->id)->assertJson(['result' => 'not_confirmed', 'name' => 'Mar']);
        $this->identify($hr, $this->code(0.9, 7), $mar->id)->assertJson(['result' => 'confirmed', 'name' => 'Mar']);

        $this->identify($hr, [], count: 0)->assertJson(['result' => 'no_face']);
        $this->identify($hr, [], count: 2)->assertJson(['result' => 'several']);

        $logs = AccessLog::where('resource_type', 'face_identify')->pluck('action');
        $this->assertCount(4, $logs); // no_face / several are not comparisons
        $this->assertStringStartsWith('match ', $logs[0]);

        $this->actingAs($hr)->get('/admin/photos')->assertOk()->assertSee('Identify a face')->assertSee('Is this Gilang (BD010)?');
        $this->identify($this->employee(role: 'Management'), $this->code(0.3))->assertForbidden();
    }

    public function test_identify_does_not_guess_between_two_look_alikes(): void
    {
        $a = User::factory()->create(['name' => 'Twin A'])->assignRole('Employee');
        $b = User::factory()->create(['name' => 'Twin B'])->assignRole('Employee');
        $this->browserFace($a, $this->code(0.30));
        $this->browserFace($b, $this->code(0.33));

        $this->identify($this->employee(role: 'Super Admin'), $this->code(0.315))
            ->assertJson(['result' => 'unsure'])->assertJsonFragment(['also' => 'Twin B']);
    }

    public function test_photo_route_needs_signature_and_permission_and_logs_every_view(): void
    {
        $this->scan($this->employee(), ['selfie' => $this->selfie(640)]);
        $check = FaceVerification::firstOrFail();
        $signed = URL::temporarySignedRoute('admin.face-photos.show', now()->addMinutes(5), ['verification' => $check->id]);

        $super = $this->employee(role: 'Super Admin');
        $this->actingAs($super)->get("/admin/face-photos/{$check->id}")->assertForbidden(); // unsigned
        $this->actingAs($this->employee(role: 'Management'))->get($signed)->assertForbidden(); // no photo permission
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

    public function test_face_test_tool_is_admin_only_and_never_shows_the_embedding(): void
    {
        $this->actingAs($this->employee(role: 'Management'))->get('/admin/face-test')->assertForbidden();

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
