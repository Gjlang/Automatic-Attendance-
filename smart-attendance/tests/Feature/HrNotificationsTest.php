<?php

namespace Tests\Feature;

use App\Jobs\SendAttendanceAlert;
use App\Models\AttendanceAlert;
use App\Models\AttendanceAttempt;
use App\Models\AttendanceRecord;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\AttendanceNeedsReview;
use App\Services\AttendanceAlertService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithFace;
use Tests\Concerns\InteractsWithGps;
use Tests\TestCase;

/** HR alerts for pending / rejected scans. Fake people and fake faces only. */
class HrNotificationsTest extends TestCase
{
    use InteractsWithFace, InteractsWithGps, RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->setUpOffice();
        $this->setUpFace();
        WorkSchedule::create(['name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-02 08:55:00');
        $this->hr = User::factory()->create(['name' => 'HR Person'])->assignRole('HR Admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(string $name = 'Test Worker', string $id = 'EMP-9'): User
    {
        return $this->registerFace(User::factory()->create(['name' => $name, 'employee_id' => $id])->assignRole('Employee'), 640);
    }

    private function scan(User $user, int $person)
    {
        return $this->actingAs($user)
            ->withSession(['attendance_nonce' => ['value' => 'n', 'expires_at' => now()->addMinutes(2)->timestamp]])
            ->post('/attendance', ['nonce' => 'n', 'selfie' => $this->selfie($person)] + $this->goodGps());
    }

    private function enable(string $mode = 'instant'): void
    {
        Setting::put('notifications_enabled', true);
        Setting::put('notifications_mode', $mode);
    }

    public function test_off_by_default_nothing_is_recorded_or_sent(): void
    {
        Notification::fake();
        $this->scan($this->employee(), 641); // face mismatch

        $this->assertSame('rejected_face_mismatch', AttendanceAttempt::firstOrFail()->final_result);
        $this->assertSame(0, AttendanceAlert::count());
        Notification::assertNothingSent();
    }

    public function test_rejected_scan_notifies_hr_with_only_the_allowed_fields(): void
    {
        Notification::fake();
        $this->enable();
        $management = User::factory()->create()->assignRole('Management');
        $inactiveHr = User::factory()->create(['status' => 'inactive'])->assignRole('HR Admin');

        $worker = $this->employee();
        $this->scan($worker, 641);

        Notification::assertSentTo($this->hr, AttendanceNeedsReview::class, function (AttendanceNeedsReview $n) {
            $this->assertSame([['name' => 'Test Worker', 'employee_id' => 'EMP-9', 'date' => '2026-12-02', 'time' => '08:55',
                'status' => 'rejected face mismatch']], $n->lines);
            $this->assertSame(route('admin.review.index'), $n->url);

            $text = $n->toText($this->hr).implode(' ', $n->toMail($this->hr)->introLines);
            foreach (['score', 'selfie', 'face/', 'embedding', (string) config('attendance.defaults.office_latitude'), '0.0'] as $forbidden) {
                $this->assertStringNotContainsStringIgnoringCase($forbidden, $text);
            }

            return true;
        });
        Notification::assertNotSentTo([$management, $inactiveHr, $worker], AttendanceNeedsReview::class);
        $this->assertSame('sent', AttendanceAlert::firstOrFail()->state);
    }

    public function test_verified_scans_send_nothing(): void
    {
        Notification::fake();
        $this->enable();
        $this->scan($this->employee(), 640);

        $this->assertSame('present_on_time', AttendanceRecord::firstOrFail()->status);
        $this->assertSame(0, AttendanceAlert::count());
        Notification::assertNothingSent();
    }

    public function test_one_alert_per_employee_per_day(): void
    {
        Notification::fake();
        $this->enable();
        $worker = $this->employee();

        $this->scan($worker, 641);
        $this->scan($worker, 642);

        Notification::assertSentToTimes($this->hr, AttendanceNeedsReview::class, 1);
        $this->assertSame(['sent', 'throttled'], AttendanceAlert::orderBy('id')->pluck('state')->all());

        // Another employee is not throttled by the first one.
        $this->scan($this->employee('Other Worker', 'EMP-10'), 641);
        Notification::assertSentToTimes($this->hr, AttendanceNeedsReview::class, 2);
    }

    public function test_outage_pending_waits_for_the_recheck_and_is_dropped_if_resolved(): void
    {
        Queue::fake();
        $this->enable();
        $worker = $this->employee();

        $this->actingAs($worker)
            ->withSession(['attendance_nonce' => ['value' => 'n', 'expires_at' => now()->addMinutes(2)->timestamp]])
            ->post('/attendance', ['nonce' => 'n', 'selfie' => $this->selfie(640, 14)] + $this->goodGps()); // height 14 = service down

        $attempt = AttendanceAttempt::firstOrFail();
        $this->assertSame('pending_face_service_unavailable', $attempt->final_result);
        Queue::assertPushed(SendAttendanceAlert::class, fn ($job) => $job->delay !== null);

        // The face re-check verified it before the alert job ran.
        $attempt->update(['final_result' => 'present_on_time']);
        Notification::fake();
        app()->call([new SendAttendanceAlert(AttendanceAlert::firstOrFail()->id), 'handle']);

        Notification::assertNothingSent();
        $this->assertSame('resolved', AttendanceAlert::firstOrFail()->state);
    }

    public function test_daily_digest_sends_one_message_with_the_days_scans(): void
    {
        Notification::fake();
        $this->enable('daily_digest');
        $a = $this->employee('Worker A', 'EMP-1');
        $b = $this->employee('Worker B', 'EMP-2');

        $this->scan($a, 641);
        $this->scan($a, 642); // same person and day: over the limit of 1
        $this->scan($b, 641);
        Notification::assertNothingSent(); // nothing until the digest runs

        $this->artisan('attendance:alert-digest')->expectsOutputToContain('Scans listed in the digest: 2')->assertSuccessful();

        Notification::assertSentToTimes($this->hr, AttendanceNeedsReview::class, 1);
        Notification::assertSentTo($this->hr, AttendanceNeedsReview::class,
            fn ($n) => $n->digest && array_column($n->lines, 'name') === ['Worker A', 'Worker B']);
        $this->assertSame(['sent', 'throttled', 'sent'], AttendanceAlert::orderBy('id')->pluck('state')->all());

        $this->artisan('attendance:alert-digest')->expectsOutputToContain('Scans listed in the digest: 0');
    }

    public function test_digest_does_nothing_in_instant_mode_or_when_off(): void
    {
        Notification::fake();
        $this->artisan('attendance:alert-digest')->expectsOutputToContain(': 0');
        $this->enable('instant');
        $this->artisan('attendance:alert-digest')->expectsOutputToContain(': 0');
        Notification::assertNothingSent();
    }

    public function test_an_alert_failure_never_breaks_the_check_in(): void
    {
        $this->enable();
        $this->app->instance(AttendanceAlertService::class, new class extends AttendanceAlertService
        {
            public function attemptFinished(int $attemptId): void
            {
                throw new \RuntimeException('mail server down');
            }
        });

        $this->scan($this->employee(), 641)->assertSessionHas('attendance_flash.kind', 'rejected');

        $this->assertSame('rejected_face_mismatch', AttendanceAttempt::firstOrFail()->final_result);
        $this->assertSame(1, AttendanceRecord::count());
    }

    public function test_no_recipients_is_recorded_not_an_error(): void
    {
        Notification::fake();
        $this->enable();
        Setting::put('notifications_recipient_role', 'Super Admin'); // nobody has it in this test

        $this->scan($this->employee(), 641);

        Notification::assertNothingSent();
        $this->assertSame('no_recipients', AttendanceAlert::firstOrFail()->state);
    }

    public function test_reviewers_see_a_waiting_badge_and_employees_do_not(): void
    {
        $worker = $this->employee();
        $this->scan($worker, 641); // rejected -> needs review

        $this->actingAs($this->hr)->get('/dashboard')->assertOk()
            ->assertSee('data-testid="review-badge"', false)
            ->assertSee('1 waiting for review');
        $this->actingAs($worker)->get('/dashboard')->assertOk()->assertDontSee('data-testid="review-badge"', false);
    }

    public function test_settings_save_and_validate_notification_options(): void
    {
        $super = User::factory()->create()->assignRole('Super Admin');
        $this->actingAs($super)->get('/admin/settings')->assertOk()->assertSee('HR notifications');

        $form = collect((new \ReflectionMethod(\App\Http\Controllers\Admin\SettingController::class, 'rules'))->invoke(new \App\Http\Controllers\Admin\SettingController))
            ->keys()->mapWithKeys(fn ($k) => [$k => Setting::get($k)])->all();

        $this->actingAs($super)->put('/admin/settings', ['notifications_recipient_role' => 'Employee', 'reason' => 'x'] + $form)
            ->assertSessionHasErrors('notifications_recipient_role'); // employees cannot review

        $this->actingAs($super)->put('/admin/settings', ['notifications_enabled' => 1, 'notifications_mode' => 'daily_digest',
            'notifications_max_per_employee_per_day' => 2, 'reason' => 'Turn on HR alerts'] + $form)->assertSessionHasNoErrors();

        $this->assertTrue(Setting::get('notifications_enabled'));
        $this->assertSame('daily_digest', Setting::get('notifications_mode'));
        $this->assertSame(2, Setting::get('notifications_max_per_employee_per_day'));
    }
}
