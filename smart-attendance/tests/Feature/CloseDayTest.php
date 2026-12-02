<?php

namespace Tests\Feature;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithFace;
use Tests\Concerns\InteractsWithGps;
use Tests\TestCase;

/** 2026-12-02 is a Wednesday, 2026-12-05 a Saturday. Default schedule 09:00-18:00 Mon-Fri. */
class CloseDayTest extends TestCase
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

    private function employee(array $attrs = []): User
    {
        return $this->registerFace(User::factory()->create($attrs)->assignRole('Employee'));
    }

    private function closeDay(string $now, ?string $date = null): void
    {
        Carbon::setTestNow($now);
        $this->artisan('attendance:close-day', $date ? ['--date' => $date] : [])->assertSuccessful();
    }

    private function statusOf(User $user, string $date): ?string
    {
        return AttendanceDay::where('user_id', $user->id)->whereDate('work_date', $date)->value('day_status');
    }

    private function scan(User $user, array $extra = [])
    {
        return $this->actingAs($user)
            ->withSession(['attendance_nonce' => ['value' => 'n', 'expires_at' => now()->addMinutes(2)->timestamp]])
            ->post('/attendance', ['nonce' => 'n', 'selfie' => $this->selfie()] + $extra + $this->goodGps());
    }

    public function test_no_check_in_on_a_working_day_is_absent(): void
    {
        $user = $this->employee();

        $this->closeDay('2026-12-02 23:59:00', '2026-12-02');

        $this->assertSame('absent', $this->statusOf($user, '2026-12-02'));
    }

    public function test_nothing_is_marked_before_the_shift_is_over(): void
    {
        $user = $this->employee();

        $this->closeDay('2026-12-02 17:00:00', '2026-12-02');

        $this->assertNull($this->statusOf($user, '2026-12-02'));
    }

    public function test_weekend_records_nothing(): void
    {
        $user = $this->employee();

        $this->closeDay('2026-12-05 23:59:00', '2026-12-05');

        $this->assertSame(0, AttendanceDay::where('user_id', $user->id)->count());
    }

    public function test_company_holiday_is_recorded_and_other_departments_holiday_is_ignored(): void
    {
        $sales = Department::create(['name' => 'Sales']);
        $ops = Department::create(['name' => 'Ops']);
        $inSales = $this->employee(['department_id' => $sales->id]);
        $inOps = $this->employee(['department_id' => $ops->id]);
        Holiday::create(['date' => '2026-12-02', 'name' => 'Sales retreat', 'department_id' => $sales->id]);

        $this->closeDay('2026-12-02 23:59:00', '2026-12-02');

        $this->assertSame('holiday', $this->statusOf($inSales, '2026-12-02'));
        $this->assertSame('absent', $this->statusOf($inOps, '2026-12-02'));

        Holiday::create(['date' => '2026-12-03', 'name' => 'Public holiday']);
        $this->closeDay('2026-12-03 23:59:00', '2026-12-03');
        $this->assertSame('holiday', $this->statusOf($inOps, '2026-12-03'));
    }

    public function test_approved_leave_is_on_leave_but_pending_or_rejected_leave_is_not(): void
    {
        $approved = $this->employee();
        $pending = $this->employee();
        $rejected = $this->employee();
        Leave::create(['user_id' => $approved->id, 'type' => 'annual', 'start_date' => '2026-12-01', 'end_date' => '2026-12-04', 'status' => 'approved']);
        Leave::create(['user_id' => $pending->id, 'type' => 'annual', 'start_date' => '2026-12-02', 'end_date' => '2026-12-02', 'status' => 'pending']);
        Leave::create(['user_id' => $rejected->id, 'type' => 'sick', 'start_date' => '2026-12-02', 'end_date' => '2026-12-02', 'status' => 'rejected']);

        $this->closeDay('2026-12-02 23:59:00', '2026-12-02');

        $this->assertSame('on_leave', $this->statusOf($approved, '2026-12-02'));
        $this->assertSame('absent', $this->statusOf($pending, '2026-12-02'));
        $this->assertSame('absent', $this->statusOf($rejected, '2026-12-02'));
    }

    public function test_attempt_waiting_for_hr_is_pending_review_not_absent(): void
    {
        $pending = $this->employee();
        $rejected = $this->employee();
        foreach ([[$pending, 'pending_low_accuracy'], [$rejected, 'rejected_outside_radius']] as [$user, $result]) {
            AttendanceAttempt::create([
                'user_id' => $user->id, 'nonce' => 'x', 'type' => 'in',
                'server_time' => '2026-12-02 09:05:00', 'final_result' => $result,
            ]);
        }

        $this->closeDay('2026-12-02 23:59:00', '2026-12-02');

        $this->assertSame('pending_review', $this->statusOf($pending, '2026-12-02'));
        $this->assertSame('pending_review', $this->statusOf($rejected, '2026-12-02'));
    }

    public function test_checked_in_employee_is_untouched_and_open_day_becomes_missing_checkout(): void
    {
        $user = $this->employee();
        Carbon::setTestNow('2026-12-02 08:55:00');
        $this->scan($user);

        $this->closeDay('2026-12-02 23:59:00', '2026-12-02');
        $day = AttendanceDay::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('present', $day->day_status);
        $this->assertSame(1, AttendanceDay::where('user_id', $user->id)->count());

        // 04:00 is only 19 h after check-in: still open.
        $this->closeDay('2026-12-03 04:00:00');
        $this->assertSame('open', $day->fresh()->status);

        // After max_open_hours (20 h) it becomes missing_checkout.
        $this->closeDay('2026-12-03 05:00:00');
        $this->assertSame('missing_checkout', $day->fresh()->status);
        $this->assertSame('missing_checkout', $day->fresh()->day_status);
    }

    public function test_running_twice_changes_nothing_and_each_run_writes_one_summary_line(): void
    {
        $users = collect([$this->employee(), $this->employee()]);

        $this->closeDay('2026-12-02 23:59:00', '2026-12-02');
        $before = AttendanceDay::orderBy('id')->get(['id', 'user_id', 'day_status', 'status'])->toArray();
        $this->closeDay('2026-12-02 23:59:30', '2026-12-02');
        $after = AttendanceDay::orderBy('id')->get(['id', 'user_id', 'day_status', 'status'])->toArray();

        $this->assertSame($before, $after);
        $this->assertCount(2, $after);
        $logs = AuditLog::where('action', 'attendance.close_day')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(2, $logs[0]->new_values['absent']);
        $this->assertSame(0, $logs[1]->new_values['absent']);
        $this->assertTrue($users->every(fn ($u) => $this->statusOf($u, '2026-12-02') === 'absent'));
    }

    public function test_night_shift_is_closed_after_it_ends_and_after_midnight_check_in_counts(): void
    {
        $night = WorkSchedule::create(['name' => 'Night', 'start_time' => '22:00', 'end_time' => '06:00', 'grace_minutes' => 10, 'working_days' => [1, 2, 3, 4, 5]]);
        $worked = $this->employee(['work_schedule_id' => $night->id]);
        $missed = $this->employee(['work_schedule_id' => $night->id]);

        Carbon::setTestNow('2026-12-03 00:30:00'); // late check-in for the 2 Dec night shift
        $this->scan($worked);

        $this->closeDay('2026-12-03 04:00:00'); // shift still running until 06:00
        $this->assertNull($this->statusOf($missed, '2026-12-02'));

        Carbon::setTestNow('2026-12-03 06:05:00');
        $this->scan($worked); // check-out, still the same open day

        $this->closeDay('2026-12-03 23:59:00'); // default run covers yesterday and today
        $this->assertSame('late', $this->statusOf($worked, '2026-12-02'));
        $this->assertSame('absent', $this->statusOf($missed, '2026-12-02'));
    }

    public function test_inactive_employees_are_skipped(): void
    {
        $user = $this->employee(['status' => 'inactive']);

        $this->closeDay('2026-12-02 23:59:00', '2026-12-02');

        $this->assertNull($this->statusOf($user, '2026-12-02'));
    }

    public function test_seeded_week_produces_the_right_statuses(): void
    {
        // Mon 7 Dec - Sun 13 Dec 2026
        $user = $this->employee();
        Holiday::create(['date' => '2026-12-10', 'name' => 'Public holiday']);
        Leave::create(['user_id' => $user->id, 'type' => 'annual', 'start_date' => '2026-12-11', 'end_date' => '2026-12-11', 'status' => 'approved']);

        $plan = [
            '2026-12-07' => ['08:50', '18:05'], // on time
            '2026-12-08' => ['09:25', '18:00'], // late
            '2026-12-09' => null,               // absent
            '2026-12-10' => null,               // holiday
            '2026-12-11' => null,               // leave
            '2026-12-12' => null,               // Saturday
            '2026-12-13' => null,               // Sunday
        ];

        foreach ($plan as $date => $times) {
            if ($times) {
                Carbon::setTestNow("$date {$times[0]}:00");
                $this->scan($user);
                Carbon::setTestNow("$date {$times[1]}:00");
                $this->scan($user);
            }
            $this->closeDay("$date 23:59:00");
        }

        $statuses = collect(array_keys($plan))->mapWithKeys(fn ($d) => [$d => $this->statusOf($user, $d)])->all();
        $this->assertSame([
            '2026-12-07' => 'present',
            '2026-12-08' => 'late',
            '2026-12-09' => 'absent',
            '2026-12-10' => 'holiday',
            '2026-12-11' => 'on_leave',
            '2026-12-12' => null,
            '2026-12-13' => null,
        ], $statuses);
    }
}
