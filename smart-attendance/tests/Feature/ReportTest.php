<?php

namespace Tests\Feature;

use App\Jobs\RunExport;
use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\Export;
use App\Models\ExportLog;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\DashboardService;
use App\Services\ReportService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Week of Mon 30 Nov - Fri 4 Dec 2026 for two employees in two departments. */
class ReportTest extends TestCase
{
    use RefreshDatabase;

    private User $aisha;

    private User $bala;

    private Department $sales;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Storage::fake('local');
        Carbon::setTestNow('2026-12-04 20:00:00');

        $this->sales = Department::create(['name' => 'Sales']);
        $ops = Department::create(['name' => 'Ops']);
        $this->aisha = User::factory()->create(['name' => 'Aisha', 'department_id' => $this->sales->id])->assignRole('Employee');
        $this->bala = User::factory()->create(['name' => 'Bala', 'department_id' => $ops->id])->assignRole('Employee');

        // Aisha: present, late (25 min), present, absent, present (8h each where present)
        $this->day($this->aisha, '2026-11-30', 'present', '08:55', '17:55');
        $this->day($this->aisha, '2026-12-01', 'late', '09:25', '18:25');
        $this->day($this->aisha, '2026-12-02', 'present', '08:50', '17:50');
        $this->day($this->aisha, '2026-12-03', 'absent');
        $this->day($this->aisha, '2026-12-04', 'present', '09:00', '18:00');
        // Bala: late (40 min), on leave x2, authorised absence, present
        $this->day($this->bala, '2026-11-30', 'late', '09:40', '18:00');
        $this->day($this->bala, '2026-12-01', 'on_leave');
        $this->day($this->bala, '2026-12-02', 'on_leave');
        $this->day($this->bala, '2026-12-03', 'authorized_absence');
        $this->day($this->bala, '2026-12-04', 'present', '08:30', '17:30');

        AttendanceAttempt::create(['user_id' => $this->bala->id, 'nonce' => 'n', 'type' => 'in', 'server_time' => '2026-12-02 08:40:00',
            'final_result' => 'rejected_outside_radius', 'location_result' => 'rejected_outside_radius', 'distance_m' => 120, 'face_score' => 0.9]);
        AttendanceAttempt::create(['user_id' => $this->aisha->id, 'nonce' => 'n', 'type' => 'in', 'server_time' => '2026-12-03 08:41:00',
            'final_result' => 'pending_face_service_unavailable']);
        AttendanceAttempt::create(['user_id' => $this->aisha->id, 'nonce' => 'n', 'type' => 'in', 'server_time' => '2026-12-04 09:00:00',
            'final_result' => 'present_on_time']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function day(User $u, string $date, string $status, ?string $in = null, ?string $out = null): void
    {
        $day = AttendanceDay::create(['user_id' => $u->id, 'work_date' => $date, 'day_status' => $status,
            'status' => $in ? 'closed' : 'no_scan', 'opened_at' => $in ? "$date $in" : null, 'closed_at' => $out ? "$date $out" : null,
            'total_minutes' => $in && $out ? (int) Carbon::parse("$date $in")->diffInMinutes(Carbon::parse("$date $out")) : null]);
        if ($in) {
            $r = AttendanceRecord::create(['user_id' => $u->id, 'attendance_day_id' => $day->id, 'type' => 'in', 'server_time' => "$date $in", 'status' => 'present_on_time']);
            $day->update(['check_in_record_id' => $r->id]);
        }
        if ($out) {
            $r = AttendanceRecord::create(['user_id' => $u->id, 'attendance_day_id' => $day->id, 'type' => 'out', 'server_time' => "$date $out", 'status' => 'checked_out']);
            $day->update(['check_out_record_id' => $r->id]);
        }
    }

    public function test_check_in_without_check_out_is_unpaid_once_the_working_hours_are_over(): void
    {
        $chen = User::factory()->create(['name' => 'Chen', 'department_id' => $this->sales->id])->assignRole('Employee');
        $this->day($chen, '2026-12-04', 'present', '08:50');
        $f = ['from' => '2026-12-04', 'to' => '2026-12-04', 'user_id' => $chen->id];

        Carbon::setTestNow('2026-12-04 17:59:00'); // still working hours: counted as attended
        $this->assertSame(1, $this->run_('daily', $f)['totals']['Attended']);

        Carbon::setTestNow('2026-12-04 18:00:00'); // working hours over, no check-out: unpaid leave
        $totals = $this->run_('daily', $f)['totals'];
        $this->assertSame([0, 1], [$totals['Attended'], $totals['Unpaid (no check-in / check-out)']]);
        $this->assertSame(1, $this->run_('absences', $f)['totals']['Unpaid (no check-in / check-out)']);
    }

    public function test_hr_changing_a_no_check_out_day_to_present_removes_the_unpaid_leave(): void
    {
        $chen = User::factory()->create(['name' => 'Chen', 'department_id' => $this->sales->id])->assignRole('Employee');
        $chen->forceFill(['created_at' => '2026-12-01 09:00:00'])->save(); // start date before the day
        $this->day($chen, '2026-12-03', 'present', '08:50');
        AttendanceDay::where('user_id', $chen->id)->update(['status' => 'missing_checkout']); // closed as stale by the system
        $f = ['from' => '2026-12-03', 'to' => '2026-12-03', 'user_id' => $chen->id];
        $board = fn () => app(\App\Services\LeaveBoardService::class)->unpaid(\Illuminate\Support\Carbon::parse('2026-12-03'), \Illuminate\Support\Carbon::parse('2026-12-03'))->get($chen->id);
        $this->assertSame(['2026-12-03'], $board());

        $hr = User::factory()->create()->assignRole('Super Admin');
        $status = fn (string $s) => $this->actingAs($hr)->post('/admin/attendance/status', ['user_id' => $chen->id, 'work_date' => '2026-12-03', 'status' => $s, 'reason' => 'Was in all day'])->assertSessionHasNoErrors();

        $status('present');
        $this->assertSame([1, 0], [$this->run_('daily', $f)['totals']['Attended'], $this->run_('daily', $f)['totals']['Unpaid (no check-in / check-out)']]);
        $this->assertNull($board()); // gone from the leave roster too
        $this->actingAs($hr)->get('/admin/attendance?from=2026-12-03&to=2026-12-03')->assertSee('data-testid="edit-times"', false);

        $status('missing_checkout'); // undone: unpaid again, and the day is never reopened for a check-out
        $this->assertSame('missing_checkout', AttendanceDay::where('user_id', $chen->id)->value('status'));
        $this->assertSame(['2026-12-03'], $board());
    }

    private function run_(string $type, array $f = []): array
    {
        return app(ReportService::class)->run($type, $f + ['from' => '2026-11-30', 'to' => '2026-12-04']);
    }

    public function test_daily_report_totals(): void
    {
        $r = $this->run_('daily');

        $this->assertCount(10, $r['rows']);
        $this->assertSame(['Days' => 10, 'Attended' => 6, 'Late' => 2, 'Unpaid (no check-in / check-out)' => 1, 'Leave / authorised' => 3, 'Holiday' => 0,
            'Pending review' => 0, 'Hours' => '53:20'], $r['totals']);
        $this->assertSame(['From' => '2026-11-30', 'To' => '2026-12-04'], $r['filters']);
        $this->assertNotEmpty($r['generated_at']);
    }

    public function test_filters_department_employee_and_status(): void
    {
        $this->assertCount(5, $this->run_('daily', ['department_id' => $this->sales->id])['rows']);
        $this->assertCount(5, $this->run_('daily', ['user_id' => $this->bala->id])['rows']);
        $this->assertCount(2, $this->run_('daily', ['status' => 'late'])['rows']);
        $this->assertSame('Sales', $this->run_('daily', ['department_id' => $this->sales->id])['filters']['Department']);
    }

    public function test_weekly_and_monthly_reports_group_per_employee(): void
    {
        $weekly = $this->run_('weekly');
        $this->assertCount(2, $weekly['rows']); // one week, two people
        $this->assertSame(['Attended' => 6, 'Late' => 2, 'Unpaid (no check-in / check-out)' => 1, 'Leave / authorised' => 3, 'Hours' => '53:20'], $weekly['totals']);

        $monthly = $this->run_('monthly');
        $this->assertCount(4, $monthly['rows']); // Nov + Dec for each
        $this->assertSame(6, $monthly['totals']['Attended']);
    }

    public function test_late_report_computes_minutes_late(): void
    {
        $r = $this->run_('late');

        $this->assertSame([25, 40], $r['rows']->pluck(5)->sort()->values()->all());
        $this->assertSame(['Late arrivals' => 2, 'Total minutes late' => 65, 'Average minutes late' => 32.5], $r['totals']);
    }

    public function test_absence_report(): void
    {
        $this->assertSame(['Unpaid (no check-in / check-out)' => 1, 'Authorised absence' => 1, 'Leave' => 2], $this->run_('absences')['totals']);
    }

    public function test_hours_report(): void
    {
        $r = $this->run_('hours');

        $this->assertSame(['Aisha', 'Bala'], $r['rows']->pluck(0)->all());
        $this->assertSame([4, 2], $r['rows']->pluck(3)->all());
        $this->assertSame(['Employees' => 2, 'Days' => 6, 'Total hours' => '53:20'], $r['totals']);
    }

    public function test_verification_failure_report_shows_scores_only_to_detail_viewers(): void
    {
        $r = $this->run_('verification_failures');
        $this->assertSame(2, $r['totals']['Failures']);
        $this->assertNotContains('Face score', $r['columns']);

        $withScores = app(ReportService::class)->run('verification_failures', ['from' => '2026-11-30', 'to' => '2026-12-04'], true);
        $this->assertContains('Face score', $withScores['columns']);

        $manager = User::factory()->create()->assignRole('Management');
        $this->actingAs($manager)->get('/admin/reports?type=verification_failures&from=2026-11-30&to=2026-12-04')
            ->assertOk()->assertSee('rejected_outside_radius')->assertDontSee('Face score');
    }

    public function test_reports_reconcile_with_the_dashboard(): void
    {
        Carbon::setTestNow('2026-12-04 20:00:00');
        $overview = app(DashboardService::class)->overview();
        $report = $this->run_('daily', ['from' => '2026-12-04', 'to' => '2026-12-04']);

        $this->assertSame($overview['present'], $report['totals']['Attended']);
        $this->assertSame($overview['late'], $report['totals']['Late']);
        $this->assertSame($overview['absent'], $report['totals']['Unpaid (no check-in / check-out)']);
    }

    public function test_report_permissions(): void
    {
        $this->actingAs(User::factory()->create()->assignRole('Employee'))->get('/admin/reports')->assertForbidden();
        $this->actingAs(User::factory()->create()->assignRole('Management'))->get('/admin/reports?type=late')->assertOk()->assertSee('Late arrivals');
        $this->actingAs(User::factory()->create()->assignRole('HR Admin'))->get('/admin/reports')->assertOk();
    }

    public function test_small_report_downloads_directly_in_each_format_and_is_logged(): void
    {
        $hr = User::factory()->create()->assignRole('HR Admin');

        foreach (['xlsx', 'csv', 'pdf'] as $format) {
            $response = $this->actingAs($hr)->get("/admin/reports/export?type=daily&from=2026-11-30&to=2026-12-04&format={$format}");
            $response->assertOk();
            $this->assertStringContainsString('.'.$format, (string) $response->headers->get('content-disposition'));
        }

        $this->assertSame(3, ExportLog::where('kind', 'report')->where('user_id', $hr->id)->count());
        $this->assertSame(10, ExportLog::first()->row_count);
        $this->assertSame(['daily'], ExportLog::first()->log_types);
    }

    public function test_large_report_goes_to_the_queue_and_becomes_downloadable(): void
    {
        config(['attendance.exports.sync_max_rows' => 3]);
        Queue::fake();
        $hr = User::factory()->create()->assignRole('HR Admin');

        $this->actingAs($hr)->get('/admin/reports/export?type=daily&from=2026-11-30&to=2026-12-04&format=xlsx')->assertRedirect('/admin/exports');

        $export = Export::firstOrFail();
        $this->assertSame('queued', $export->status);
        Queue::assertPushed(RunExport::class);

        app()->call([new RunExport($export->id), 'handle']);
        $export->refresh();
        $this->assertSame('ready', $export->status);
        $this->assertSame(10, $export->row_count);
        $this->actingAs($hr)->get("/admin/exports/{$export->id}/download")->assertOk();
    }
}
