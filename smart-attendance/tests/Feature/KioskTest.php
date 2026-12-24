<?php

namespace Tests\Feature;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\FaceProfile;
use App\Models\Kiosk;
use App\Models\Leave;
use App\Models\Setting;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceService;
use App\Services\DashboardService;
use App\Services\Face\BrowserFaceVerifier;
use App\Support\UnpaidLeave;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithFace;
use Tests\TestCase;

/**
 * R27 kiosk check-in (Plan B: a paired device, no kiosk account). Face codes are 128 numbers: each test person sits
 * on their own axis (score between two people ~0.29), so "who is it" is predictable. Wed 2026-12-02, office 09:00-18:00.
 */
class KioskTest extends TestCase
{
    use InteractsWithFace, RefreshDatabase;

    private User $hr;

    private int $axis = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->setUpFace(); // fake liveness driver (passes unless the image height says otherwise)
        WorkSchedule::create(['name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-02 08:55:00');
        $this->hr = User::factory()->create(['name' => 'Hr Person', 'employee_id' => 'HR1'])->assignRole('HR Admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------- helpers ----------

    private function code(int $axis, float $value = 0.5, array $extra = []): array
    {
        $v = array_fill(0, 128, 0.0);
        $v[$axis] = $value;
        foreach ($extra as $i => $x) {
            $v[$i] = $x;
        }

        return $v;
    }

    /** An employee with a browser-made face code; returns [user, their code]. */
    private function person(string $name, string $id, array $attrs = []): array
    {
        $code = $this->code($this->axis++);
        $user = User::factory()->create(['name' => $name, 'employee_id' => $id] + $attrs)->assignRole('Employee');
        FaceProfile::create(['user_id' => $user->id, 'embedding_encrypted' => $code, 'model_version' => BrowserFaceVerifier::MODEL, 'quality' => 0.9]);

        return [$user, $code];
    }

    private function kiosk(array $attrs = []): array
    {
        $token = Str::random(64);
        $kiosk = Kiosk::create($attrs + ['name' => 'Front door', 'token_hash' => hash('sha256', $token), 'active' => true]);

        return [$kiosk, $token];
    }

    private function identify(string $token, array $code, int $count = 1, float $score = 0.9)
    {
        return $this->withCredentials()->withCookie(Kiosk::COOKIE, $token) // JSON test requests send cookies only with credentials
            ->postJson('/kiosk/identify', ['face_descriptor' => json_encode($code), 'face_count' => $count, 'face_score' => $score]);
    }

    private function confirm(string $token, array $code, array $data = [])
    {
        $data['selfie'] ??= $this->selfie();
        $data['frames'] ??= $this->burst(3);

        return $this->withCookie(Kiosk::COOKIE, $token)->withHeaders(['Accept' => 'application/json'])->post('/kiosk/confirm', $data + [
            'nonce' => session('attendance_nonce')['value'] ?? 'none',
            'face_descriptor' => json_encode($code), 'face_count' => 1, 'face_score' => 0.9, 'device_time' => now()->toIso8601String(),
        ]);
    }

    /** identify + confirm in one go. */
    private function scan(string $token, array $code, array $data = [])
    {
        $this->identify($token, $code)->assertOk()->assertJsonPath('result', 'match');

        return $this->confirm($token, $code, $data)->assertOk();
    }

    // ---------- pairing and device binding ----------

    public function test_hr_pairs_this_device_gets_a_kiosk_only_cookie_and_is_signed_out(): void
    {
        $this->actingAs($this->hr)->get('/admin/kiosks')->assertOk()->assertSee('Make this device a kiosk')
            ->assertSee('data-testid="fake-liveness-warning"', false)->assertSee('GPS and the office QR code are not used');
        $this->actingAs($this->hr)->post('/admin/kiosks/pair', ['name' => 'Front door'])->assertSessionHasErrors('reason');

        $response = $this->actingAs($this->hr)->post('/admin/kiosks/pair', ['name' => 'Front door', 'allowed_ips' => '', 'reason' => 'New tablet at the entrance']);
        $response->assertRedirect('/kiosk');
        $this->assertGuest();
        $cookie = $response->getCookie(Kiosk::COOKIE);
        $this->assertSame('/kiosk', $cookie->getPath());
        $this->assertTrue($cookie->isHttpOnly());

        $kiosk = Kiosk::sole();
        $this->assertSame(hash('sha256', $cookie->getValue()), $kiosk->token_hash); // only the hash is stored
        $this->assertSame($this->hr->id, $kiosk->paired_by);
        $this->assertSame('New tablet at the entrance', AuditLog::where('action', 'kiosk.paired')->sole()->reason);
        $this->withCookie(Kiosk::COOKIE, $cookie->getValue())->get('/kiosk')->assertOk()->assertSee('data-kiosk', false)->assertSee('Front door');
    }

    public function test_only_hr_and_super_admin_manage_kiosks(): void
    {
        [$bala] = $this->person('Bala', 'E001');
        $mgmt = User::factory()->create()->assignRole('Management');
        foreach ([$bala, $mgmt] as $u) {
            $this->actingAs($u)->get('/admin/kiosks')->assertForbidden();
            $this->actingAs($u)->post('/admin/kiosks/pair', ['name' => 'X', 'reason' => 'try it'])->assertForbidden();
        }
        $this->assertSame(0, Kiosk::count());
    }

    public function test_unknown_or_revoked_cookie_gets_the_not_set_up_page(): void
    {
        $this->get('/kiosk')->assertForbidden()->assertSee('This device is not set up');
        $this->withCookie(Kiosk::COOKIE, 'made-up')->get('/kiosk')->assertForbidden()->assertSee('This device is not set up');
        $this->withCredentials()->postJson('/kiosk/identify', ['face_count' => 1])->assertForbidden()->assertJsonPath('result', 'not_set_up');

        [$kiosk, $token] = $this->kiosk();
        $this->withCookie(Kiosk::COOKIE, $token)->get('/kiosk')->assertOk();
        $this->actingAs($this->hr)->post("/admin/kiosks/{$kiosk->id}/revoke", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->hr)->post("/admin/kiosks/{$kiosk->id}/revoke", ['reason' => 'Tablet lost'])->assertSessionHasNoErrors();
        auth()->logout();
        $this->assertNotNull($kiosk->fresh()->revoked_at);
        $this->assertSame('Tablet lost', AuditLog::where('action', 'kiosk.revoked')->sole()->reason);
        $this->withCookie(Kiosk::COOKIE, $token)->get('/kiosk')->assertForbidden()->assertSee('This device is not set up');
    }

    public function test_the_kiosk_cookie_reaches_no_other_page(): void
    {
        [, $token] = $this->kiosk();
        $this->withCookie(Kiosk::COOKIE, $token)->get('/attendance')->assertRedirect('/login');
        $this->withCookie(Kiosk::COOKIE, $token)->get('/my-attendance')->assertRedirect('/login');
        $this->withCookie(Kiosk::COOKIE, $token)->get('/admin/review')->assertRedirect('/login');
        $this->withCookie(Kiosk::COOKIE, $token)->post('/attendance', ['nonce' => 'x'])->assertRedirect('/login');
        $this->assertSame(0, AttendanceAttempt::count());
    }

    public function test_ip_allowlist_and_its_changes_are_audited(): void
    {
        [$kiosk, $token] = $this->kiosk(['allowed_ips' => '10.1.1.1']);
        $this->withCookie(Kiosk::COOKIE, $token)->get('/kiosk')->assertForbidden(); // tests come from 127.0.0.1
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.1.1'])->withCookie(Kiosk::COOKIE, $token)->get('/kiosk')->assertOk();

        $this->actingAs($this->hr)->put("/admin/kiosks/{$kiosk->id}", ['name' => 'Lobby', 'allowed_ips' => 'not-an-ip', 'reason' => 'Move'])
            ->assertSessionHasErrors('allowed_ips');
        $this->actingAs($this->hr)->put("/admin/kiosks/{$kiosk->id}", ['name' => 'Lobby', 'allowed_ips' => '10.1.1.1, 127.0.0.1', 'reason' => 'Office VPN'])
            ->assertSessionHasNoErrors();
        auth()->logout();
        $this->assertSame(['Lobby', '10.1.1.1, 127.0.0.1'], [$kiosk->fresh()->name, $kiosk->fresh()->allowed_ips]);
        $this->assertSame(['name' => 'Front door', 'allowed_ips' => '10.1.1.1'], AuditLog::where('action', 'kiosk.updated')->sole()->old_values);
        $this->withCookie(Kiosk::COOKIE, $token)->get('/kiosk')->assertOk();
    }

    // ---------- identification ----------

    public function test_match_shows_id_and_name_only_never_a_score_or_another_name(): void
    {
        [, $code] = $this->person('Bala', 'E001');
        $this->person('Chen', 'E002');
        [, $token] = $this->kiosk();

        $r = $this->identify($token, $code)->assertOk()
            ->assertJson(['result' => 'match', 'label' => 'E001 - Bala', 'next' => 'checkin'])
            ->assertJsonMissingPath('score')->assertJsonMissingPath('margin');
        $this->assertStringNotContainsString('Chen', $r->getContent());
    }

    public function test_below_threshold_or_too_close_to_the_second_best_is_not_recognised(): void
    {
        [, $bala] = $this->person('Bala', 'E001');
        [, $token] = $this->kiosk();
        $unknown = "We couldn't recognise you. Use your phone or ask HR.";

        // 0.5 away from Bala's code: score 0.5 < 0.55.
        $this->identify($token, $this->code(0, 0.5, [50 => 0.5]))->assertJson(['result' => 'unknown', 'message' => $unknown]);
        // 0.4 away: score 0.6, passes.
        $this->identify($token, $this->code(0, 0.5, [50 => 0.4]))->assertJsonPath('result', 'match');

        // A look-alike 0.05 away from Bala: best 1.0, second 0.95, margin 0.05 < 0.08 -> do not guess.
        $twin = User::factory()->create(['name' => 'Twin', 'employee_id' => 'E009'])->assignRole('Employee');
        FaceProfile::create(['user_id' => $twin->id, 'embedding_encrypted' => $this->code(0, 0.5, [60 => 0.05]), 'model_version' => BrowserFaceVerifier::MODEL]);
        $r = $this->identify($token, $bala)->assertJson(['result' => 'unknown']);
        $this->assertStringNotContainsString('Bala', $r->getContent());

        // Two faces, and a poor picture.
        $this->identify($token, [], 2)->assertJson(['result' => 'several', 'message' => 'One person at a time, please.']);
        $this->identify($token, $this->code(0, 0.5), 1, 0.4)->assertJsonPath('result', 'unclear');
    }

    public function test_inactive_and_archived_employees_are_never_matched(): void
    {
        [, $gone] = $this->person('Gone', 'E010', ['status' => 'inactive']);
        [, $archived] = $this->person('Archived', 'E011', ['archived_at' => now()]);
        [, $token] = $this->kiosk();

        $this->identify($token, $gone)->assertJsonPath('result', 'unknown');
        $this->identify($token, $archived)->assertJsonPath('result', 'unknown');
    }

    public function test_five_unrecognised_in_two_minutes_pause_the_kiosk_for_a_minute(): void
    {
        $this->person('Bala', 'E001');
        [, $token] = $this->kiosk();
        [, $other] = $this->kiosk(['name' => 'Back door']);
        $stranger = $this->code(100);

        foreach (range(1, 5) as $i) {
            $this->identify($token, $stranger)->assertJsonPath('result', 'unknown');
        }
        $this->identify($token, $stranger)->assertJsonPath('result', 'paused');
        $this->identify($other, $stranger)->assertJsonPath('result', 'unknown'); // counted per kiosk

        Carbon::setTestNow(now()->addSeconds(61));
        $this->identify($token, $stranger)->assertJsonPath('result', 'unknown');
    }

    // ---------- saving ----------

    public function test_pilot_scan_is_pending_for_that_employee_with_a_kiosk_badge_and_no_new_device(): void
    {
        [$bala, $code] = $this->person('Bala', 'E001');
        [$kiosk, $token] = $this->kiosk();

        $this->scan($token, $code)->assertJson(['ok' => true, 'kind' => 'pending'])
            ->assertJsonPath('message', 'Check-in recorded at 08:55, waiting for HR.');

        $attempt = AttendanceAttempt::sole();
        $this->assertSame([$bala->id, $kiosk->id, null, 'not_required', 'face_verified', 'liveness_passed', 'pending_kiosk_review'],
            [$attempt->user_id, $attempt->kiosk_id, $attempt->trusted_device_id, $attempt->location_result, $attempt->face_result, $attempt->liveness_result, $attempt->final_result]);
        $this->assertGreaterThan(0.5, $attempt->match_margin); // well ahead of the second-best face
        $this->assertFalse($attempt->flags['new_device']);
        $this->assertSame(0, TrustedDevice::count()); // no "New device" for anyone

        $record = AttendanceRecord::sole();
        $this->assertSame(['kiosk', 'pending_verification', true], [$record->source, $record->status, $record->needs_review]);
        $this->assertStringContainsString('Kiosk: Front door', $record->review_reason);
        $day = AttendanceDay::sole();
        $this->assertSame(['open', 'pending_review', '08:55'], [$day->status, $day->day_status, $day->opened_at->format('H:i')]);
        $this->assertNull(session('attendance_nonce')); // nonce used up

        $this->actingAs($this->hr)->get('/admin/review')->assertOk()->assertSee('data-testid="kiosk-badge"', false)->assertSee('Kiosk: Front door');
        $this->actingAs($this->hr)->get('/admin/photos?date=2026-12-02')->assertOk()->assertSee('Kiosk: Front door');
        $this->actingAs($this->hr)->get('/admin/kiosks')->assertSee('E001 - Bala');
    }

    public function test_auto_verify_is_super_admin_only_audited_and_verifies_kiosk_scans(): void
    {
        $this->actingAs($this->hr)->post('/admin/kiosks/auto-verify', ['enabled' => 1, 'reason' => 'pilot done'])->assertForbidden();
        $super = User::factory()->create()->assignRole('Super Admin');
        $this->actingAs($super)->post('/admin/kiosks/auto-verify', ['enabled' => 1])->assertSessionHasErrors('reason');
        $this->actingAs($super)->post('/admin/kiosks/auto-verify', ['enabled' => 1, 'reason' => 'Pilot went well'])->assertSessionHasNoErrors();
        auth()->logout();
        $this->assertTrue((bool) Setting::get('kiosk_auto_verify'));
        $this->assertSame('Pilot went well', AuditLog::where('action', 'settings.kiosk_auto_verify')->sole()->reason);

        [, $code] = $this->person('Bala', 'E001');
        [, $token] = $this->kiosk();
        $this->scan($token, $code)->assertJson(['kind' => 'success', 'message' => 'Check-in saved at 08:55. Thank you.']);
        $record = AttendanceRecord::sole();
        $this->assertSame(['present_on_time', false, 'kiosk'], [$record->status, $record->needs_review, $record->source]);
    }

    public function test_checkout_follows_the_phone_rules_too_early_then_saved_then_done(): void
    {
        [, $code] = $this->person('Bala', 'E001');
        [, $token] = $this->kiosk();
        $this->scan($token, $code);

        Carbon::setTestNow('2026-12-02 12:00:00');
        $this->identify($token, $code)->assertJson(['next' => 'too_early'])->assertJsonPath('message', fn ($m) => str_contains($m, 'Check-out opens at 18:00'));
        $this->confirm($token, $code)->assertJson(['ok' => false, 'kind' => 'too_early']);
        $this->assertSame(1, AttendanceRecord::count());

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->identify($token, $code)->assertJsonPath('next', 'checkout');
        $this->confirm($token, $code)->assertJson(['kind' => 'pending', 'message' => 'Check-out recorded at 18:05, waiting for HR.']);
        $day = AttendanceDay::sole();
        $this->assertSame('closed', $day->status);
        $this->assertSame('kiosk', $day->checkOut->source);

        Carbon::setTestNow('2026-12-02 18:30:00');
        $this->identify($token, $code)->assertJson(['next' => 'done', 'message' => 'You already checked out at 18:05.']);
    }

    public function test_a_different_face_at_confirm_or_an_old_claim_saves_nothing(): void
    {
        [, $bala] = $this->person('Bala', 'E001');
        [, $chen] = $this->person('Chen', 'E002');
        [, $token] = $this->kiosk();

        $this->identify($token, $bala)->assertJsonPath('label', 'E001 - Bala');
        $this->confirm($token, $chen)->assertJson(['ok' => false, 'kind' => 'error']); // someone else stepped in
        $this->identify($token, $bala);
        Carbon::setTestNow(now()->addSeconds(61));
        $this->confirm($token, $bala)->assertJson(['ok' => false, 'kind' => 'expired']);
        $this->confirm($token, $bala)->assertJson(['ok' => false, 'kind' => 'expired']); // no claim at all
        $this->assertSame(0, AttendanceAttempt::count());
    }

    public function test_scans_are_limited_per_kiosk_and_employee_not_per_device(): void
    {
        Setting::put('kiosk_scans_per_employee_per_minute', 1);
        [, $bala] = $this->person('Bala', 'E001');
        [, $chen] = $this->person('Chen', 'E002');
        [, $token] = $this->kiosk();

        $this->scan($token, $bala)->assertJsonPath('kind', 'pending');
        $this->scan($token, $bala)->assertJson(['ok' => false, 'message' => 'Too many scans. Please wait a minute.']);
        $this->scan($token, $chen)->assertJsonPath('kind', 'pending'); // the next person in the queue is not blocked
    }

    public function test_replay_fix_same_spot_daily_selfies_pass_but_burst_checks_still_run(): void
    {
        [, $code] = $this->person('Bala', 'E001');
        [, $token] = $this->kiosk();
        Setting::put('kiosk_auto_verify', true);
        $same = $this->selfie();
        $bytes = file_get_contents($same->getRealPath());
        $again = fn () => UploadedFile::fake()->createWithContent('selfie.jpg', $bytes);

        $this->scan($token, $code, ['selfie' => $again()]);
        Carbon::setTestNow('2026-12-03 08:55:00'); // next morning: the same picture again (fixed camera, same spot)
        $this->scan($token, $code, ['selfie' => $again()])->assertJsonPath('kind', 'success');
        $this->assertSame('liveness_passed', AttendanceAttempt::latest('id')->first()->liveness_result);

        // A still image fed in (all frames identical) is still refused.
        Carbon::setTestNow('2026-12-04 08:55:00');
        $this->scan($token, $code, ['selfie' => $again(), 'frames' => [$again(), $again(), $again()]])->assertJson(['ok' => false, 'kind' => 'rejected']);
        $this->assertSame('rejected_liveness', AttendanceAttempt::latest('id')->first()->liveness_result);
    }

    public function test_a_photo_spoof_seen_by_real_liveness_is_rejected(): void
    {
        [, $code] = $this->person('Bala', 'E001');
        [, $token] = $this->kiosk();
        $this->scan($token, $code, ['selfie' => $this->selfie(640, 21), 'frames' => $this->burst(3, 640, 21)])->assertJsonPath('kind', 'rejected');
        $this->assertSame('rejected', AttendanceRecord::sole()->status);
    }

    public function test_leave_warning_is_shown_and_attendance_is_still_recorded_like_the_phone(): void
    {
        [$bala, $code] = $this->person('Bala', 'E001');
        Leave::create(['user_id' => $bala->id, 'type' => 'annual', 'start_date' => '2026-12-02', 'end_date' => '2026-12-02', 'status' => 'approved']);
        [, $token] = $this->kiosk();
        $this->identify($token, $code)->assertJsonPath('warnings.0', fn ($w) => str_contains($w, 'approved leave today'));
        $this->confirm($token, $code)->assertJsonPath('kind', 'pending');
    }

    public function test_pending_kiosk_days_show_everywhere_and_never_count_as_unpaid_leave(): void
    {
        [$bala, $code] = $this->person('Bala', 'E001');
        [, $token] = $this->kiosk();
        $this->scan($token, $code);
        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->scan($token, $code);
        Carbon::setTestNow('2026-12-03 10:00:00'); // the day is over

        $day = AttendanceDay::sole();
        $this->assertNotSame('absent', UnpaidLeave::status($day));
        $summary = app(AttendanceService::class)->monthSummary($bala, Carbon::parse('2026-12-01'));
        $this->assertSame('pending_review', $summary['dates']['2026-12-02']['status']);
        $this->assertSame(0, $summary['totals']['absent']);
        $this->actingAs($bala)->get('/my-attendance?month=2026-12')->assertOk()->assertSee('Pending')->assertSee('08:55');

        $row = app(DashboardService::class)->rows(Carbon::parse('2026-12-02'), Carbon::parse('2026-12-02'), [])->firstWhere('user_id', $bala->id);
        $this->assertSame(['08:55', '18:05', 'pending_review'], [$row['check_in'], $row['check_out'], $row['status']]);
        $this->assertTrue($row['needs_review']);

        // HR approves both kiosk records: a normal present day.
        foreach (AttendanceRecord::orderBy('id')->get() as $r) {
            $this->actingAs($this->hr)->post("/admin/review/{$r->id}/approve", ['comment' => 'Seen on the kiosk photo'])->assertSessionHasNoErrors();
        }
        $this->assertSame('present', AttendanceDay::sole()->day_status);
        $this->assertNotSame('absent', UnpaidLeave::status(AttendanceDay::sole()));
    }
}
