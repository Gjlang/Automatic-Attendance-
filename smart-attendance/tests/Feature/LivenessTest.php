<?php

namespace Tests\Feature;

use App\Jobs\RetryFaceVerification;
use App\Models\AccessLog;
use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\FaceProfile;
use App\Models\LivenessCheck;
use App\Models\LivenessLabTest;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Face\BrowserFaceVerifier;
use App\Services\Liveness\FakeLivenessVerifier;
use App\Services\Liveness\HttpLivenessVerifier;
use App\Services\Liveness\LivenessServiceUnavailable;
use App\Services\Liveness\ReplayGuard;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\Concerns\InteractsWithFace;
use Tests\Concerns\InteractsWithGps;
use Tests\TestCase;

class LivenessTest extends TestCase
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

    private function employee(string $role = 'Employee'): User
    {
        return $this->registerFace(User::factory()->create()->assignRole($role), 640);
    }

    /** Opens the page (issues nonce + challenge), then submits with that nonce. */
    private function scanViaPage(User $user, array $data = [], ?string $token = null)
    {
        $page = $this->actingAs($user);
        if ($token) {
            $page = $page->withCookie(config('attendance.device_cookie'), $token);
        }
        $page->get('/attendance')->assertOk();

        return $this->submit($user, session('attendance_nonce')['value'], $data, $token);
    }

    private function submit(User $user, string $nonce, array $data = [], ?string $token = null)
    {
        $request = $this->actingAs($user);
        if ($token) {
            $request = $request->withCookie(config('attendance.device_cookie'), $token);
        }

        // Burst frames match the selfie's size (as a real camera would), unless the test sends its own.
        $data['selfie'] ??= $this->selfie();
        [$w, $h] = getimagesize($data['selfie']->getRealPath());
        $data['frames'] ??= $this->burst(3, $w, $h);

        return $request->post('/attendance', ['nonce' => $nonce] + $data + $this->goodGps());
    }

    private function lastAttempt(): AttendanceAttempt
    {
        return AttendanceAttempt::latest('id')->firstOrFail();
    }

    public function test_an_unusable_burst_frame_is_reported_as_a_photo_problem_not_a_location_problem(): void
    {
        $user = $this->employee();
        $tooBig = UploadedFile::fake()->image('frame1.jpg', 640, 480)->size(config('attendance.face.max_upload_kb') + 1);

        $this->scanViaPage($user, ['frames' => [$tooBig]])->assertSessionHasErrors('frames.0');

        $this->actingAs($user)->get('/attendance')
            ->assertSee('The selfie could not be used')
            ->assertDontSee('location data');
        $this->assertSame(0, AttendanceAttempt::count());
    }

    // ---------- fake driver ----------

    public function test_fake_driver_pass_fail_borderline_and_outage(): void
    {
        $fake = new FakeLivenessVerifier;
        $check = fn (int $h) => $fake->check(($img = $this->selfie(640, $h))->getRealPath());

        $this->assertTrue($check(480)->passed);
        $this->assertSame(0.95, $check(480)->score);

        $spoof = $check(21);
        $this->assertFalse($spoof->passed);
        $this->assertSame('spoof_detected', $spoof->reason);

        $borderline = $check(22);
        $this->assertTrue($borderline->passed);
        $this->assertLessThan(0.7 + 0.1, $borderline->score);

        $this->expectException(LivenessServiceUnavailable::class);
        $check(23);
    }

    // ---------- flow ----------

    public function test_live_burst_is_verified_and_logged_separately(): void
    {
        $this->scanViaPage($this->employee());

        $attempt = $this->lastAttempt();
        $this->assertSame('present_on_time', $attempt->final_result);
        $this->assertSame('location_verified', $attempt->location_result);
        $this->assertSame('face_verified', $attempt->face_result);
        $this->assertSame('liveness_passed', $attempt->liveness_result);
        $this->assertSame(0.95, $attempt->liveness_score);
        $this->assertSame('gps_face_liveness', $attempt->flags['verification']);

        $check = LivenessCheck::firstOrFail();
        $this->assertSame('liveness_passed', $check->result);
        $this->assertSame('none', $check->challenge);
        $this->assertSame(4, $check->signals['frames']);
        $this->assertCount(3, $attempt->faceVerifications()->first()->frame_paths);
    }

    public function test_failed_liveness_is_rejected_for_hr_not_absent(): void
    {
        $this->scanViaPage($this->employee(), ['selfie' => $this->selfie(640, 21)]);

        $record = AttendanceRecord::firstOrFail();
        $this->assertSame('rejected', $record->status);
        $this->assertTrue($record->needs_review);
        $this->assertStringContainsString('Liveness check failed', $record->review_reason);
        $this->assertSame('rejected_liveness', $this->lastAttempt()->final_result);
        $this->assertSame('face_verified', $this->lastAttempt()->face_result); // the face itself matched
        $this->assertSame('pending_review', AttendanceDay::firstOrFail()->day_status);
    }

    public function test_liveness_outage_is_pending_and_retried_later(): void
    {
        Queue::fake();
        $user = $this->employee();

        $this->scanViaPage($user, ['selfie' => $this->selfie(640, 23)])->assertSessionHas('attendance_flash.verify_attempt');

        $attempt = $this->lastAttempt();
        $this->assertSame('pending_liveness_service_unavailable', $attempt->final_result);
        $this->assertSame('pending_verification', AttendanceRecord::firstOrFail()->status);
        Queue::assertPushed(RetryFaceVerification::class);

        // Service back: swap the stored selfie for a live one and run the job.
        $path = $attempt->faceVerifications()->first()->selfie_path;
        $live = $this->selfie(640);
        Storage::disk(config('attendance.face.disk'))->put($path, file_get_contents($live->getRealPath()));
        app()->call([new RetryFaceVerification($attempt->id), 'handle']);

        $this->assertSame('present_on_time', AttendanceRecord::firstOrFail()->status);
        $this->assertSame('liveness_passed', $attempt->fresh()->liveness_result);
        $this->assertSame(2, LivenessCheck::count()); // outage row + real result
    }

    public function test_retry_that_finds_a_spoof_rejects_the_record(): void
    {
        Queue::fake();
        $user = $this->employee();
        $this->scanViaPage($user, ['selfie' => $this->selfie(640, 23)]);
        $attempt = $this->lastAttempt();

        $path = $attempt->faceVerifications()->first()->selfie_path;
        $spoof = $this->selfie(640, 21);
        Storage::disk(config('attendance.face.disk'))->put($path, file_get_contents($spoof->getRealPath()));
        app()->call([new RetryFaceVerification($attempt->id), 'handle']);

        $this->assertSame('rejected', AttendanceRecord::firstOrFail()->status);
        $this->assertSame('rejected_liveness', $attempt->fresh()->final_result);
    }

    public function test_retry_with_the_browser_face_driver_keeps_the_face_match_of_the_scan(): void
    {
        Queue::fake();
        config(['attendance.face.driver' => 'browser']);
        $code = array_fill(0, 128, 0.0);
        $code[0] = 0.3;
        $user = User::factory()->create()->assignRole('Employee');
        FaceProfile::create(['user_id' => $user->id, 'embedding_encrypted' => $code,
            'model_version' => BrowserFaceVerifier::MODEL, 'quality' => 0.9]);

        // Face matches (code made on the phone), liveness service down (fake driver: height 23).
        $this->scanViaPage($user, ['selfie' => $this->selfie(640, 23),
            'face_descriptor' => json_encode($code), 'face_count' => 1, 'face_score' => 0.9]);
        $attempt = $this->lastAttempt();
        $this->assertSame('face_verified', $attempt->face_result);
        $this->assertSame('pending_liveness_service_unavailable', $attempt->final_result);

        // Service back. The job runs in the queue worker, where there is no scan request (and so no face code).
        $path = $attempt->faceVerifications()->first()->selfie_path;
        $live = $this->selfie(640);
        Storage::disk(config('attendance.face.disk'))->put($path, file_get_contents($live->getRealPath()));
        $this->app->instance('request', Request::create('/'));
        app()->call([new RetryFaceVerification($attempt->id), 'handle']);

        $attempt->refresh();
        $this->assertSame('face_verified', $attempt->face_result);
        $this->assertSame('liveness_passed', $attempt->liveness_result);
        $this->assertSame('present_on_time', AttendanceRecord::firstOrFail()->status);
    }

    // ---------- challenge ----------

    public function test_challenge_is_issued_by_the_server_and_checked(): void
    {
        Setting::put('liveness_challenge', 'blink');
        $user = $this->employee();

        $this->actingAs($user)->get('/attendance')->assertSee('blink');
        $this->assertSame('blink', session('attendance_nonce')['challenge']);

        // Burst where the movement was not performed.
        $this->submit($user, session('attendance_nonce')['value'], ['selfie' => $this->selfie(640, 24), 'challenge' => 'none']);

        $this->assertSame('rejected_liveness', $this->lastAttempt()->final_result);
        $check = LivenessCheck::firstOrFail();
        $this->assertSame('blink', $check->challenge); // the client's "challenge=none" was ignored
        $this->assertSame('challenge_failed', $check->reason);
    }

    public function test_challenge_cannot_be_replayed_across_attempts(): void
    {
        Setting::put('liveness_challenge', 'turn_head');
        $user = $this->employee();

        $this->actingAs($user)->get('/attendance');
        $oldNonce = session('attendance_nonce')['value'];
        $this->actingAs($user)->get('/attendance'); // new attempt: new nonce + challenge, old one is gone

        $this->submit($user, $oldNonce)->assertSessionHas('attendance_flash.kind', 'error');
        $this->assertSame(0, AttendanceAttempt::count());

        // The valid nonce works once, then it is spent.
        $nonce = session('attendance_nonce')['value'];
        $this->submit($user, $nonce);
        $this->assertSame(1, AttendanceAttempt::count());
        $this->submit($user, $nonce)->assertSessionHas('attendance_flash.kind', 'error');
        $this->assertSame(1, AttendanceAttempt::count());
    }

    // ---------- replay guard ----------

    public function test_reused_selfie_is_rejected(): void
    {
        $user = $this->employee();
        $selfie = $this->selfie();
        $copy = UploadedFile::fake()->createWithContent('again.jpg', file_get_contents($selfie->getRealPath()));
        $token = $this->scanViaPage($user, ['selfie' => $selfie])->getCookie(config('attendance.device_cookie'))->getValue();

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scanViaPage($user, ['selfie' => $copy], $token);

        $this->assertSame('rejected_liveness', $this->lastAttempt()->final_result);
        $this->assertSame('duplicate_image', LivenessCheck::latest('id')->first()->reason);
        $this->assertSame('open', AttendanceDay::firstOrFail()->status); // check-out not accepted
    }

    public function test_reused_selfie_outside_the_period_is_allowed(): void
    {
        Setting::put('liveness_duplicate_days', 1);
        $user = $this->employee();
        $selfie = $this->selfie();
        $copy = UploadedFile::fake()->createWithContent('again.jpg', file_get_contents($selfie->getRealPath()));
        $this->scanViaPage($user, ['selfie' => $selfie]);

        Carbon::setTestNow('2026-12-04 08:55:00');
        $this->scanViaPage($user, ['selfie' => $copy]);

        $this->assertNotSame('rejected_liveness', $this->lastAttempt()->final_result);
    }

    public function test_identical_frames_in_the_burst_are_rejected(): void
    {
        $frame = $this->selfie();
        $same = fn () => UploadedFile::fake()->createWithContent('f.jpg', file_get_contents($frame->getRealPath()));

        $this->scanViaPage($this->employee(), ['selfie' => $same(), 'frames' => [$same(), $same()]]);

        $this->assertSame('rejected_liveness', $this->lastAttempt()->final_result);
        $this->assertSame('identical_frames', LivenessCheck::firstOrFail()->reason);
    }

    /** JPEG with an APP1 EXIF block holding one IFD0 entry (big-endian TIFF), inserted after SOI. */
    private function jpegWithExif(string $entry, string $data = ''): UploadedFile
    {
        $selfie = $this->selfie();
        $jpeg = file_get_contents($selfie->getRealPath());
        $tiff = "MM\x00\x2A".pack('N', 8)."\x00\x01".$entry.pack('N', 0).$data; // data starts at offset 26
        $app1 = "\xFF\xE1".pack('n', 2 + 6 + strlen($tiff))."Exif\x00\x00".$tiff;

        return UploadedFile::fake()->createWithContent('photo.jpg', substr($jpeg, 0, 2).$app1.substr($jpeg, 2));
    }

    public function test_photo_file_with_camera_exif_is_rejected(): void
    {
        // Make = "Apple": what a photo taken with the camera app (and then uploaded) carries.
        $photo = $this->jpegWithExif("\x01\x0F\x00\x02".pack('N', 6).pack('N', 26), "Apple\x00");
        $this->assertSame('Apple', @exif_read_data($photo->getRealPath())['Make'] ?? null); // the fixture really parses

        $this->scanViaPage($this->employee(), ['selfie' => $photo]);

        $this->assertSame('exif_present', LivenessCheck::firstOrFail()->reason);
        $this->assertSame('rejected_liveness', $this->lastAttempt()->final_result);
    }

    public function test_iphone_safari_technical_exif_is_accepted(): void
    {
        // Safari on iPhone adds a small EXIF block to canvas JPEGs (here: Orientation only, no camera details).
        $selfie = $this->jpegWithExif("\x01\x12\x00\x03".pack('N', 1)."\x00\x01\x00\x00");
        $this->assertArrayHasKey('Orientation', @exif_read_data($selfie->getRealPath()) ?: []);

        $this->scanViaPage($this->employee(), ['selfie' => $selfie]);

        $this->assertNotSame('exif_present', LivenessCheck::first()?->reason);
        $this->assertNotSame('rejected_liveness', $this->lastAttempt()->final_result);
    }

    public function test_dhash_tolerates_recompression_but_not_a_different_picture(): void
    {
        $guard = new ReplayGuard;
        $a = $this->selfie();
        $img = imagecreatefromjpeg($a->getRealPath());
        ob_start();
        imagejpeg($img, null, 40); // heavier compression
        $b = UploadedFile::fake()->createWithContent('b.jpg', (string) ob_get_clean());
        $c = $this->selfie();

        $this->assertLessThanOrEqual(5, ReplayGuard::hamming($guard->dhash($a->getRealPath()), $guard->dhash($b->getRealPath())));
        $this->assertGreaterThan(5, ReplayGuard::hamming($guard->dhash($a->getRealPath()), $guard->dhash($c->getRealPath())));
    }

    // ---------- check-out strictness ----------

    public function test_gps_and_face_check_out_skips_liveness_after_a_clear_morning(): void
    {
        Setting::put('checkout_verification_mode', 'gps_and_face');
        $user = $this->employee();
        $token = $this->scanViaPage($user)->getCookie(config('attendance.device_cookie'))->getValue(); // score 0.95

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scanViaPage($user, ['selfie' => $this->selfie(640, 21)], $token); // would fail liveness

        $this->assertSame('checked_out', AttendanceDay::firstOrFail()->checkOut->status);
        $this->assertSame('not_required', $this->lastAttempt()->liveness_result);
        $this->assertSame(1, LivenessCheck::count());
    }

    public function test_gps_and_face_check_out_rechecks_liveness_after_a_borderline_morning(): void
    {
        Setting::put('checkout_verification_mode', 'gps_and_face');
        $user = $this->employee();
        $token = $this->scanViaPage($user, ['selfie' => $this->selfie(640, 22)])->getCookie(config('attendance.device_cookie'))->getValue();
        $this->assertSame('present_on_time', $this->lastAttempt()->final_result); // borderline still passes

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scanViaPage($user, ['selfie' => $this->selfie(640, 21)], $token);

        $this->assertSame('rejected_liveness', $this->lastAttempt()->final_result);
        $this->assertSame(2, LivenessCheck::count());
    }

    public function test_full_mode_check_out_always_runs_liveness(): void
    {
        $user = $this->employee();
        $token = $this->scanViaPage($user)->getCookie(config('attendance.device_cookie'))->getValue();

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scanViaPage($user, [], $token);

        $this->assertSame('liveness_passed', $this->lastAttempt()->liveness_result);
        $this->assertSame(2, LivenessCheck::count());
    }

    // ---------- http driver ----------

    public function test_http_driver_sends_frames_and_challenge_and_maps_outage(): void
    {
        config(['attendance.face.http.url' => 'http://face.internal', 'attendance.face.http.secret' => 's3cret']);
        Http::fake(['face.internal/liveness' => Http::sequence()
            ->push(['score' => 0.83, 'reason' => null, 'model_version' => 'heuristic-v1', 'signals' => ['motion' => 0.6]])
            ->push([], 503)]);
        $frames = [$this->selfie(), $this->selfie(), $this->selfie()];
        $paths = array_map(fn ($f) => $f->getRealPath(), $frames);

        $result = (new HttpLivenessVerifier)->check($paths[0], ['frames' => $paths, 'challenge' => 'blink']);
        $this->assertTrue($result->passed);
        Http::assertSent(fn (HttpRequest $r) => $r->hasHeader('X-Shared-Secret', 's3cret')
            && collect($r->data())->where('name', 'frames')->count() === 3
            && collect($r->data())->firstWhere('name', 'challenge')['contents'] === 'blink');

        $this->expectException(LivenessServiceUnavailable::class);
        (new HttpLivenessVerifier)->check($paths[0], ['frames' => $paths]);
    }

    // ---------- test lab ----------

    public function test_liveness_lab_is_super_admin_only_and_logs_results(): void
    {
        $this->actingAs($this->employee('Management'))->get('/admin/liveness-lab')->assertForbidden();

        $admin = $this->employee('Super Admin');
        $this->actingAs($admin)->post('/admin/liveness-lab', [
            'sample_type' => 'printed_photo', 'challenge' => 'none', 'frames' => [$this->selfie(640, 21), $this->selfie(640, 21)],
        ])->assertOk()->assertSee('FAILED');
        $this->actingAs($admin)->post('/admin/liveness-lab', [
            'sample_type' => 'live_face', 'challenge' => 'none', 'note' => 'Pixel 8', 'frames' => $this->burst(4),
        ])->assertOk()->assertSee('PASSED');

        $this->assertSame(2, LivenessLabTest::count());
        $this->assertSame(2, AccessLog::where('resource_type', 'liveness_lab')->count());
        $this->actingAs($admin)->get('/admin/liveness-lab')->assertSee('printed photo')->assertSee('0.10')->assertSee('0.95');
        Storage::disk(config('attendance.face.disk'))->assertDirectoryEmpty('/'); // lab frames are not stored
    }

    public function test_liveness_checks_are_append_only(): void
    {
        $this->scanViaPage($this->employee());

        $this->expectException(LogicException::class);
        LivenessCheck::firstOrFail()->update(['score' => 1]);
    }
}
