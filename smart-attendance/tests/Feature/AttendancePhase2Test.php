<?php

namespace Tests\Feature;

use App\Models\AttendanceBreak;
use App\Models\AttendanceDay;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithFace;
use Tests\Concerns\InteractsWithGps;
use Tests\TestCase;

class AttendancePhase2Test extends TestCase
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
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(string $role = 'Employee'): User
    {
        return $this->registerFace(User::factory()->create()->assignRole($role));
    }

    private function send(User $user, string $url, array $data = [], ?string $token = null)
    {
        $request = $this->actingAs($user)
            ->withSession(['attendance_nonce' => ['value' => 'n', 'expires_at' => now()->addMinutes(2)->timestamp]]);
        if ($token) {
            $request = $request->withCookie(config('attendance.device_cookie'), $token);
        }

        return $request->post($url, ['nonce' => 'n', 'selfie' => $this->selfie()] + $data + $this->goodGps());
    }

    // ---------- breaks ----------

    public function test_breaks_are_off_by_default(): void
    {
        Carbon::setTestNow('2026-12-02 08:55:00');
        $user = $this->employee();
        $this->send($user, '/attendance');

        Carbon::setTestNow('2026-12-02 12:00:00');
        $this->actingAs($user)->get('/attendance')->assertDontSee('Start break');
        $this->send($user, '/attendance/break', ['break' => 'start']);

        $this->assertSame(0, AttendanceBreak::count());
    }

    public function test_full_day_with_a_break_on_the_same_device(): void
    {
        Setting::put('breaks_enabled', true);
        $user = $this->employee();

        Carbon::setTestNow('2026-12-02 08:55:00');
        $token = $this->send($user, '/attendance')->getCookie(config('attendance.device_cookie'))->getValue();

        Carbon::setTestNow('2026-12-02 12:00:00');
        $this->actingAs($user)->get('/attendance')->assertSee('Start break');
        $this->send($user, '/attendance/break', ['break' => 'start']);
        $this->actingAs($user)->get('/attendance')->assertSee('End break');

        Carbon::setTestNow('2026-12-02 13:00:00');
        $this->send($user, '/attendance/break', ['break' => 'end']);

        Carbon::setTestNow('2026-12-02 18:05:00');
        $this->send($user, '/attendance', [], $token);

        $day = AttendanceDay::firstOrFail();
        $this->assertSame('closed', $day->status);
        $this->assertSame(60, $day->break_minutes);
        $this->assertSame(550 - 60, $day->total_minutes);
        $this->assertFalse($day->checkOut->needs_review); // same device, no flag
    }

    public function test_checking_out_during_a_break_ends_the_break(): void
    {
        Setting::put('breaks_enabled', true);
        $user = $this->employee();
        Carbon::setTestNow('2026-12-02 09:00:00');
        $this->send($user, '/attendance');
        Carbon::setTestNow('2026-12-02 17:30:00');
        $this->send($user, '/attendance/break', ['break' => 'start']);
        Carbon::setTestNow('2026-12-02 18:00:00');
        $this->send($user, '/attendance');

        $break = AttendanceBreak::firstOrFail();
        $this->assertSame('auto_checkout', $break->source);
        $this->assertSame(510, AttendanceDay::firstOrFail()->total_minutes); // 540 - 30
    }

    public function test_break_cannot_start_before_check_in(): void
    {
        Setting::put('breaks_enabled', true);
        Carbon::setTestNow('2026-12-02 08:00:00');

        $this->send($this->employee(), '/attendance/break', ['break' => 'start']);

        $this->assertSame(0, AttendanceBreak::count());
    }

    // ---------- my attendance ----------

    public function test_employee_sees_only_their_own_history(): void
    {
        $me = $this->employee();
        $other = $this->employee();
        AttendanceDay::create(['user_id' => $me->id, 'work_date' => '2026-12-02', 'opened_at' => '2026-12-02 08:51:00',
            'closed_at' => '2026-12-02 18:02:00', 'total_minutes' => 551, 'status' => 'closed', 'day_status' => 'present']);
        AttendanceDay::create(['user_id' => $other->id, 'work_date' => '2026-12-03', 'opened_at' => '2026-12-03 07:13:00',
            'status' => 'open', 'day_status' => 'late']);

        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->actingAs($me)->get('/my-attendance?user_id='.$other->id)
            ->assertOk()
            ->assertSee('08:51')
            ->assertDontSee('07:13')
            ->assertViewHas('totals', fn ($t) => $t['present'] === 1 && $t['late'] === 0 && $t['worked_minutes'] === 551);
    }

    public function test_month_shows_leave_and_holiday_even_before_close_day_ran(): void
    {
        $me = $this->employee();
        Leave::create(['user_id' => $me->id, 'type' => 'annual', 'start_date' => '2026-12-14', 'end_date' => '2026-12-15', 'status' => 'approved']);
        Holiday::create(['date' => '2026-12-25', 'name' => 'Christmas']);

        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->actingAs($me)->get('/my-attendance')
            ->assertViewHas('totals', fn ($t) => $t['on_leave'] === 2 && $t['holiday'] === 1);
    }

    public function test_user_without_attendance_permission_cannot_open_my_attendance(): void
    {
        $this->actingAs(User::factory()->create())->get('/my-attendance')->assertForbidden();
    }

    // ---------- rate limit ----------

    public function test_too_many_scans_show_a_friendly_page(): void
    {
        config(['attendance.rate_limits.per_user_per_minute' => 2]);
        $user = $this->employee();
        Carbon::setTestNow('2026-12-02 08:55:00');

        $this->send($user, '/attendance');
        $this->send($user, '/attendance');
        $this->send($user, '/attendance')->assertStatus(429)->assertSee('Too many tries');
    }

    public function test_per_ip_limit_applies_across_users(): void
    {
        config(['attendance.rate_limits.per_ip_per_minute' => 2]);
        Carbon::setTestNow('2026-12-02 08:55:00');

        $this->send($this->employee(), '/attendance');
        $this->send($this->employee(), '/attendance');
        $this->send($this->employee(), '/attendance')->assertStatus(429);
    }

    // ---------- QR and PWA ----------

    public function test_printable_qr_has_bilingual_instructions_and_is_super_admin_only(): void
    {
        $this->actingAs($this->employee('Super Admin'))->get('/admin/qr/print')
            ->assertOk()
            ->assertSee(config('app.name'))
            ->assertSee('Cara guna')
            ->assertSee('This QR code is permanent');

        $this->actingAs($this->employee('Management'))->get('/admin/qr/print')->assertForbidden();
    }

    public function test_manifest_uses_the_app_name(): void
    {
        $this->get('/manifest.webmanifest')
            ->assertOk()
            ->assertJsonPath('name', config('app.name'))
            ->assertJsonPath('start_url', '/attendance');
    }

    public function test_service_worker_never_caches_attendance(): void
    {
        $sw = file_get_contents(public_path('sw.js'));

        $this->assertStringContainsString("startsWith('/build/')", $sw);
        $this->assertStringNotContainsString("'/attendance'", $sw);
    }
}
