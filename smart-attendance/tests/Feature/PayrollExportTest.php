<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\ExportLog;
use App\Models\Leave;
use App\Models\PayPeriodLock;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\PayrollService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** Fake employees only. December 2026; default schedule 09:00-18:00 Mon-Fri. */
class PayrollExportTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private User $worker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create([
            'name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true,
        ]);
        Carbon::setTestNow('2026-12-20 12:00:00');
        $this->hr = User::factory()->create(['name' => 'Zed HR', 'employee_id' => 'T-900'])->assignRole('HR Admin');
        $this->worker = User::factory()->create([
            'name' => 'Amy Worker', 'employee_id' => 'T-100', 'created_at' => '2026-01-05', 'department_id' => Department::create(['name' => 'Ops'])->id,
        ])->assignRole('Employee');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function day(User $user, string $date, string $status, ?int $minutes = null, ?string $checkIn = null): AttendanceDay
    {
        $day = AttendanceDay::create([
            'user_id' => $user->id, 'work_date' => $date, 'opened_at' => $checkIn ? "$date $checkIn:00" : null,
            'status' => $minutes === null ? 'no_scan' : 'closed', 'day_status' => $status, 'total_minutes' => $minutes,
        ]);
        if ($checkIn) {
            $record = AttendanceRecord::create([
                'user_id' => $user->id, 'attendance_day_id' => $day->id, 'type' => 'in',
                'server_time' => "$date $checkIn:00", 'status' => $status === 'late' ? 'present_late' : 'present_on_time',
            ]);
            $day->update(['check_in_record_id' => $record->id]);
        }
        if ($checkIn && $minutes !== null) { // worked minutes: the day has its check-out too
            $out = AttendanceRecord::create(['user_id' => $user->id, 'attendance_day_id' => $day->id, 'type' => 'out',
                'server_time' => Carbon::parse("$date $checkIn:00")->addMinutes($minutes), 'status' => 'checked_out']);
            $day->update(['check_out_record_id' => $out->id]);
        }

        return $day;
    }

    private function fullMonth(): void
    {
        $this->day($this->worker, '2026-12-01', 'present', 540, '09:00');       // 60 min overtime
        $this->day($this->worker, '2026-12-02', 'late', 600, '09:25');          // 25 min late, 120 overtime
        $this->day($this->worker, '2026-12-03', 'absent');
        $this->day($this->worker, '2026-12-04', 'on_leave');
        $this->day($this->worker, '2026-12-07', 'on_leave');
        $this->day($this->worker, '2026-12-08', 'holiday');
        $this->day($this->worker, '2026-12-09', 'pending_review');
        $this->day($this->worker, '2026-12-10', 'missing_checkout', null, '08:55');
        $this->day($this->worker, '2026-12-11', 'authorized_absence');
        $this->day($this->worker, '2026-11-30', 'absent');                      // outside the period
        Leave::create(['user_id' => $this->worker->id, 'type' => 'annual', 'start_date' => '2026-12-04', 'end_date' => '2026-12-04', 'status' => 'approved']);
        Leave::create(['user_id' => $this->worker->id, 'type' => 'sick', 'start_date' => '2026-12-07', 'end_date' => '2026-12-07', 'status' => 'approved']);
    }

    private function rowFor(array $rows, string $employeeId): ?array
    {
        return collect($rows)->firstWhere('employee_id', $employeeId);
    }

    private function csv(array $query = []): array
    {
        $response = $this->actingAs($this->hr)->get(route('admin.payroll.export', $query + ['format' => 'csv']))
            ->assertOk()->assertDownload('payroll-2026-12-01_2026-12-31.csv');
        $lines = array_map(fn ($l) => str_getcsv($l, escape: ''), array_filter(explode("\n", $response->streamedContent())));

        return array_map(fn ($l) => array_combine($lines[0], $l), array_slice($lines, 1)) + ['header' => $lines[0]];
    }

    public function test_pay_period_follows_the_start_day_setting(): void
    {
        $payroll = app(PayrollService::class);
        $span = fn ($date) => array_map(fn ($d) => $d->toDateString(), $payroll->period(Carbon::parse($date)));

        $this->assertSame(['2026-12-01', '2026-12-31'], $span('2026-12-20'));
        Setting::put('payroll_period_start_day', 26);
        $this->assertSame(['2026-11-26', '2026-12-25'], $span('2026-12-07'));
        $this->assertSame(['2026-12-26', '2027-01-25'], $span('2026-12-26'));
        $this->assertSame(['2027-01-26', '2027-02-25'], $span('2027-02-25'));
        $this->assertCount(12, $payroll->recentPeriods());
    }

    public function test_figures_per_employee(): void
    {
        $this->fullMonth();
        User::factory()->create(['status' => 'inactive', 'employee_id' => 'T-OLD'])->assignRole('Employee');
        [$start, $end] = app(PayrollService::class)->period();

        $rows = app(PayrollService::class)->compute($start, $end);
        $amy = $this->rowFor($rows, 'T-100');

        $this->assertSame([
            'period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'employee_id' => 'T-100', 'name' => 'Amy Worker',
            'department' => 'Ops', 'days_worked' => 3, 'late_count' => 1, 'late_minutes' => 25, 'absent_days' => 1,
            'approved_leave_days' => 2, 'leave_days_by_type' => 'annual:1;sick:1', 'authorised_absence_days' => 1,
            'holiday_days' => 1, 'pending_review_days' => 1, 'missing_checkout_days' => 1,
            'work_minutes' => 1140, 'work_hours' => '19.00', 'overtime_minutes' => 180, 'overtime_hours' => '3.00',
            'overtime_multiplier' => '1.5', 'ul_days' => 2, // UL: 3 Dec no check-in + 10 Dec no check-out
        ], $amy);

        // Employees without attendance are listed with zeros; inactive ones without attendance are not.
        $this->assertSame(0, $this->rowFor($rows, 'T-900')['days_worked']);
        $this->assertNull($this->rowFor($rows, 'T-OLD'));
    }

    public function test_ul_column_counts_no_check_out_after_hours_and_locked_periods_never_change(): void
    {
        $this->fullMonth();
        [$start, $end] = app(PayrollService::class)->period();
        Carbon::setTestNow('2026-12-21 17:00:00');
        $this->day($this->worker, '2026-12-21', 'present', null, '08:50'); // today, no check-out yet
        $ul = fn () => $this->rowFor(app(PayrollService::class)->rows($start, $end), 'T-100')['ul_days'];
        $this->assertSame(2, $ul());               // before 18:00 it is not UL yet
        Carbon::setTestNow('2026-12-21 18:00:00');
        $this->assertSame(3, $ul());               // working hours over, still no check-out: UL

        $this->actingAs($this->hr)->get(route('admin.payroll.index'))->assertSee('UL (no check-in / check-out)')
            ->assertSee('data-testid="ul-days" >3<', false);

        // Locked: the saved figures stay, whatever happens afterwards.
        app(PayrollService::class)->lock($start, $end, $this->hr);
        $this->day($this->worker, '2026-12-14', 'absent');
        $this->assertSame(3, $ul());

        // A period locked before R20 has no ul_days: it stays empty (never recomputed).
        \App\Models\PayPeriodLock::query()->update(['snapshot' => collect(app(PayrollService::class)->compute($start, $end))
            ->map(fn ($r) => \Illuminate\Support\Arr::except($r, 'ul_days'))->all()]);
        $this->assertNull($this->rowFor(app(PayrollService::class)->rows($start, $end), 'T-100')['ul_days'] ?? null);
        $this->assertSame('', $this->csv()[0]['ul_days']);
    }

    public function test_overtime_threshold_is_a_setting(): void
    {
        $this->fullMonth();
        Setting::put('payroll_overtime_threshold_minutes', 570);
        Setting::put('payroll_overtime_multiplier', 2);
        [$start, $end] = app(PayrollService::class)->period();

        $amy = $this->rowFor(app(PayrollService::class)->compute($start, $end), 'T-100');

        $this->assertSame(30, $amy['overtime_minutes']);
        $this->assertSame('0.50', $amy['overtime_hours']);
        $this->assertSame('2', $amy['overtime_multiplier']);
    }

    public function test_csv_has_the_documented_header_and_is_logged_without_personal_data(): void
    {
        $this->fullMonth();
        $this->worker->update(['name' => '=HYPERLINK("x")']);

        $csv = $this->csv();

        $this->assertSame(PayrollService::COLUMNS, $csv['header']);
        $amy = collect($csv)->except('header')->firstWhere('employee_id', 'T-100');
        $this->assertSame("'=HYPERLINK(\"x\")", $amy['name']);
        $this->assertSame('19.00', $amy['work_hours']);
        $this->assertSame('no', $amy['locked']);

        $log = ExportLog::sole();
        $this->assertSame('payroll', $log->kind);
        $this->assertSame(['period' => '2026-12-01_2026-12-31'], $log->filters);
        $this->assertSame(2, $log->row_count);
        $this->assertTrue(AccessLog::where('action', 'exported:2026-12-01_2026-12-31')->exists());

        // Every documented column is in the doc, in order.
        $doc = file_get_contents(base_path('docs/payroll-export.md'));
        foreach (PayrollService::COLUMNS as $i => $column) {
            $this->assertStringContainsString('| '.($i + 1)." | `{$column}` |", $doc);
        }
    }

    public function test_excel_download_and_screen(): void
    {
        $this->fullMonth();

        $this->worker->update(['employee_id' => '00123']);

        $response = $this->actingAs($this->hr)->get(route('admin.payroll.export', ['format' => 'xlsx']))
            ->assertOk()->assertDownload('payroll-2026-12-01_2026-12-31.xlsx');
        $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
        $this->assertSame(PayrollService::COLUMNS, $sheet->rangeToArray('A1:W1')[0]);
        $this->assertSame('00123', $sheet->getCell('C2')->getValue()); // Amy sorts first; zeros kept
        $this->assertSame(1140, $sheet->getCell('P2')->getValue());     // work_minutes stays a number
        $this->actingAs($this->hr)->get(route('admin.payroll.index', ['period' => '2026-11-15']))
            ->assertOk()->assertSee('Amy Worker')->assertSee('01 Nov 2026');
        $this->actingAs($this->hr)->get(route('admin.payroll.export', ['format' => 'pdf']))->assertSessionHasErrors('format');
    }

    public function test_locked_period_exports_the_snapshot_until_unlocked(): void
    {
        $this->fullMonth();
        $this->actingAs($this->hr)->post(route('admin.payroll.lock'), ['period' => '2026-12-05'])->assertSessionHasNoErrors();

        $lock = PayPeriodLock::sole();
        $this->assertSame($this->hr->id, (int) $lock->locked_by);
        $this->assertSame('2026-12-01', $lock->period_start->toDateString());
        $this->assertTrue(AuditLog::where('action', 'payroll.locked')->exists());

        // A later correction does not change the locked figures, but the screen warns.
        AttendanceDay::where('user_id', $this->worker->id)->whereDate('work_date', '2026-12-03')->update(['day_status' => 'authorized_absence']);
        $amy = collect($this->csv())->except('header')->firstWhere('employee_id', 'T-100');
        $this->assertSame('1', $amy['absent_days']);
        $this->assertSame('yes', $amy['locked']);
        $this->actingAs($this->hr)->get(route('admin.payroll.index'))->assertSee('has changed since it was locked');

        $this->actingAs($this->hr)->post(route('admin.payroll.lock'))->assertSessionHasErrors('period');
        $this->actingAs($this->hr)->post(route('admin.payroll.unlock'), ['reason' => ''])->assertSessionHasErrors('reason');

        $this->actingAs($this->hr)->post(route('admin.payroll.unlock'), ['reason' => 'Late correction for T-100'])->assertSessionHasNoErrors();
        $this->assertNotNull($lock->fresh()->unlocked_at);
        $this->assertSame('Late correction for T-100', $lock->fresh()->unlock_reason);
        $this->assertTrue(AuditLog::where('action', 'payroll.unlocked')->exists());

        $amy = collect($this->csv())->except('header')->firstWhere('employee_id', 'T-100');
        $this->assertSame('0', $amy['absent_days']);
        $this->assertSame('no', $amy['locked']);
        $this->actingAs($this->hr)->get(route('admin.payroll.index'))->assertSee('Late correction for T-100');
        $this->actingAs($this->hr)->post(route('admin.payroll.unlock'), ['reason' => 'Again please'])->assertSessionHasErrors('period');
    }

    public function test_only_hr_can_use_payroll(): void
    {
        $management = User::factory()->create()->assignRole('Management');

        foreach ([$management, $this->worker] as $user) {
            $this->actingAs($user)->get(route('admin.payroll.index'))->assertForbidden();
            $this->actingAs($user)->get(route('admin.payroll.export', ['format' => 'csv']))->assertForbidden();
            $this->actingAs($user)->post(route('admin.payroll.lock'))->assertForbidden();
            $this->actingAs($user)->get('/dashboard')->assertDontSee('Payroll export');
        }
        $this->assertSame(0, PayPeriodLock::count());
        $this->actingAs($this->hr)->get('/dashboard')->assertSee('Payroll export');
    }

    public function test_settings_form_saves_payroll_settings(): void
    {
        $admin = User::factory()->create()->assignRole('Super Admin');
        $payload = collect(config('attendance.defaults'))->except(['office_latitude', 'office_longitude'])
            ->filter(fn ($v) => ! is_bool($v))->all() + ['reason' => 'Payroll setup'];

        $this->actingAs($admin)->put('/admin/settings', ['payroll_period_start_day' => 29] + $payload)
            ->assertSessionHasErrors('payroll_period_start_day');
        $this->actingAs($admin)->put('/admin/settings', ['payroll_period_start_day' => 26, 'payroll_overtime_threshold_minutes' => 450] + $payload)
            ->assertSessionHasNoErrors();

        $this->assertSame(26, (int) Setting::get('payroll_period_start_day'));
        $this->assertSame(450, (int) Setting::get('payroll_overtime_threshold_minutes'));
    }
}
