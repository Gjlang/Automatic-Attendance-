<?php

namespace Tests\Feature;

use App\Mail\DailyAttendanceMail;
use App\Mail\LeaveMonitorMail;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\LeaveEntitlement;
use App\Models\PayPeriodLock;
use App\Models\ReportRun;
use App\Models\Setting;
use App\Models\SopVideo;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\DashboardService;
use App\Services\LeaveBoardService;
use App\Services\LeaveService;
use App\Services\ScheduledReportService;
use App\Support\Mp4Check;
use App\Support\UnpaidLeave;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** R14: leave board, whole year sheet, carry-forward, unpaid leave (no check-in / check-out), report emails, SOP videos admin. "Today" is Monday 2026-12-14 09:15. */
class LeaveBoardAndReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-14 09:15:00');
        Storage::fake('local');
        Mail::fake();
        Notification::fake();
        $this->super = User::factory()->create(['name' => 'Annie', 'email' => 'annie@bluedale.com.my', 'created_at' => '2025-01-01'])->assignRole('Super Admin');
        $this->hr = User::factory()->create(['name' => 'Hr Person', 'email' => 'hr@example.com', 'created_at' => '2025-01-01'])->assignRole('HR Admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(string $name, array $attrs = []): User
    {
        return User::factory()->create($attrs + ['name' => $name, 'created_at' => '2025-01-01', 'annual_leave_days' => 14])->assignRole('Employee');
    }

    private function leave(User $u, string $type, string $from, string $to, string $status = 'approved'): Leave
    {
        return Leave::create(['user_id' => $u->id, 'type' => $type, 'start_date' => $from, 'end_date' => $to, 'status' => $status, 'days' => 1]);
    }

    private function checkIn(User $u, string $date, string $time = '08:55:00'): AttendanceDay
    {
        $day = AttendanceDay::create(['user_id' => $u->id, 'work_date' => $date, 'opened_at' => "$date $time", 'status' => 'open', 'day_status' => 'present']);
        $rec = AttendanceRecord::create(['user_id' => $u->id, 'attendance_day_id' => $day->id, 'type' => 'in', 'server_time' => "$date $time", 'status' => 'present_on_time']);
        // A full day: a check-in without a check-out would be unpaid leave once the working hours are over.
        $out = AttendanceRecord::create(['user_id' => $u->id, 'attendance_day_id' => $day->id, 'type' => 'out', 'server_time' => "$date 18:05:00", 'status' => 'checked_out']);
        $day->update(['check_in_record_id' => $rec->id, 'check_out_record_id' => $out->id]);

        return $day;
    }

    private function board(): LeaveBoardService
    {
        return app(LeaveBoardService::class);
    }

    // ---------- leave board ----------

    public function test_ent_btd_matches_the_paper_sheet(): void
    {
        $old = $this->employee('Chang');
        $asOf = Carbon::parse('2026-12-08');
        $this->assertSame(18, $this->board()->earnedToDate(20, $old, 2026, $asOf));
        $this->assertSame(16, $this->board()->earnedToDate(18, $old, 2026, $asOf));
        $this->assertSame(11, $this->board()->earnedToDate(13, $old, 2026, $asOf));
        $joined = $this->employee('Sharifah', ['join_date' => '2026-03-02']);
        $this->assertSame(7, $this->board()->earnedToDate(8, $joined, 2026, $asOf)); // 9 of 10 months
        $this->assertSame(8, $this->board()->earnedToDate(8, $joined, 2026, Carbon::parse('2027-01-05')));
        $this->assertSame(0, $this->board()->earnedToDate(8, $joined, 2027, $asOf));
    }

    public function test_board_counts_working_days_only_and_shows_taken_pending_balance(): void
    {
        $bala = $this->employee('Bala', ['company' => 'Bluedale Media (M) Sdn. Bhd.']);
        LeaveEntitlement::create(['user_id' => $bala->id, 'year' => 2026, 'eligible' => true, 'entitled_days' => 14, 'carried_forward_days' => 2]);
        Holiday::create(['date' => '2026-12-02', 'name' => 'Company day']);
        $this->leave($bala, 'annual', '2026-12-01', '2026-12-03');   // Tue-Thu, Wed is a holiday: 2 days
        $this->leave($bala, 'annual', '2026-12-05', '2026-12-06');   // weekend only: 0 days
        $this->leave($bala, 'sick', '2026-11-02', '2026-11-02');
        $this->leave($bala, 'annual', '2026-12-21', '2026-12-22', 'pending');

        $row = $this->board()->board(2026, null, false)['rows']->firstWhere('user.id', $bala->id);
        $this->assertSame(2, $row['alt']);
        $this->assertSame(1, $row['mct']);
        $this->assertSame(2, $row['pending']);
        $this->assertSame(14, $row['balance']); // 2 B/F + 14 AL - 2
        $this->assertSame(['1 & 3 - AL'], $row['cells'][12]);
        $this->assertSame(['2 - MC'], $row['cells'][11]);
        $this->assertSame('BMMSB', $row['group']);
    }

    public function test_board_save_needs_a_reason_audits_changes_and_ineligible_blocks_annual_leave(): void
    {
        Setting::put('leave_requests_enabled', true);
        $bala = $this->employee('Bala');
        $row = ['eligible' => '0', 'entitled_days' => '14', 'carried_forward_days' => '0', 'note' => 'Contract', 'company' => '', 'join_date' => ''];

        $this->actingAs($this->hr)->post(route('admin.leave-board.save'), ['year' => 2026, 'rows' => [$bala->id => $row]])->assertSessionHasErrors('reason');
        $this->assertSame(0, LeaveEntitlement::count());

        $this->post(route('admin.leave-board.save'), ['year' => 2026, 'reason' => 'Contract staff', 'rows' => [$bala->id => $row]])
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Saved: 1 employee(s) changed.');
        $this->assertFalse(LeaveEntitlement::sole()->eligible);
        $audit = AuditLog::where('action', 'leave_entitlement.updated')->sole();
        $this->assertSame('Contract staff', $audit->reason);
        $this->assertSame(['year' => 2026, 'eligible' => false, 'note' => 'Contract'], $audit->new_values);

        // Same values again: nothing written, nothing audited.
        $this->post(route('admin.leave-board.save'), ['year' => 2026, 'reason' => 'Again', 'rows' => [$bala->id => $row]])->assertSessionHas('status', 'Nothing changed.');
        $this->assertSame(1, AuditLog::where('action', 'leave_entitlement.updated')->count());

        $this->actingAs($bala)->post('/my-leave', ['type' => 'annual', 'start_date' => '2026-12-21', 'end_date' => '2026-12-22', 'note' => 'Trip',
            'company' => 'Bluedale Media (M) Sdn. Bhd.', 'signature' => LeaveAndShiftsTest::SIGNATURE])->assertSessionHasErrors('type');
        $this->assertSame(0, Leave::count());
        $this->actingAs($bala)->get(route('admin.leave-board.index'))->assertForbidden();
    }

    public function test_owners_are_not_eligible_by_default_and_show_no_entitlement(): void
    {
        $this->employee('Bala');
        $page = $this->actingAs($this->hr)->get(route('admin.leave-board.index'))->assertOk();
        $page->assertSee('Leave roster 2026')->assertSee('NO ENTITLEMENT'); // Annie (owner) on the board
        $this->assertFalse($this->board()->entitlement($this->super, 2026)['eligible']);
    }

    public function test_start_next_year_previews_caps_applies_once_and_audits(): void
    {
        $bala = $this->employee('Bala');
        $chen = $this->employee('Chen', ['annual_leave_days' => 10]);
        $this->leave($chen, 'annual', '2026-12-01', '2026-12-04'); // 4 days: 6 unused
        $this->board()->saveRules(2027, ['carry_max' => 5, 'default_days' => 16], $this->hr, 'Policy 2027');

        $preview = $this->actingAs($this->hr)->get(route('admin.leave-board.rules', ['year' => 2026, 'preview' => 1]))->assertOk();
        $preview->assertSee('Start next year')->assertSee('carry['.$bala->id.']', false);
        $p = $this->board()->carryPreview(2026)->keyBy(fn ($r) => $r['user']->id);
        $this->assertSame(14, $p[$bala->id]['unused']);
        $this->assertSame(5, $p[$bala->id]['carry']); // capped
        $this->assertSame(5, $p[$chen->id]['carry']);
        $this->assertSame(0, LeaveEntitlement::where('year', 2027)->count()); // preview writes nothing

        $this->post(route('admin.leave-board.carry'), ['year' => 2026, 'carry' => [$bala->id => 5, $chen->id => 3]])->assertSessionHasErrors('reason');
        foreach ([1, 2] as $run) {
            $this->post(route('admin.leave-board.carry'), ['year' => 2026, 'reason' => 'Year end', 'carry' => [$bala->id => 5, $chen->id => 3]])
                ->assertRedirect(route('admin.leave-board.index', ['year' => 2027]));
        }
        $next = LeaveEntitlement::where('year', 2027)->get()->keyBy('user_id');
        $this->assertSame(5, $next[$bala->id]->carried_forward_days);
        $this->assertSame(3, $next[$chen->id]->carried_forward_days); // HR adjusted it
        $this->assertSame(16, $next[$bala->id]->entitled_days);       // the 2027 default
        $this->assertSame(2, AuditLog::where('action', 'leave_carry_forward.applied')->count()); // second run changed nothing
        $this->assertNotNull($this->board()->rules(2027)['carry_applied_at']);
    }

    public function test_carried_days_expire_but_days_used_before_expiry_still_count(): void
    {
        $bala = $this->employee('Bala');
        LeaveEntitlement::create(['user_id' => $bala->id, 'year' => 2026, 'eligible' => true, 'entitled_days' => 14, 'carried_forward_days' => 5]);
        $this->board()->saveRules(2026, ['carry_expires' => '2026-03-31'], $this->hr, 'Policy');
        $this->leave($bala, 'annual', '2026-03-02', '2026-03-03'); // 2 days before expiry

        $row = $this->board()->board(2026, null, false)['rows']->firstWhere('user.id', $bala->id);
        $this->assertSame(2, $row['carried_valid']);
        $this->assertSame(14, $row['balance']); // 2 + 14 - 2
    }

    // ---------- whole year sheet ----------

    public function test_whole_year_page_print_and_excel_have_the_paper_layout_and_are_formula_safe(): void
    {
        $bala = $this->employee('=HYPERLINK("x")', ['company' => 'Bluedale Integrated (M) Sdn. Bhd.', 'join_date' => '2024-05-02']);
        $this->employee('Owner Two', ['email' => 'lyndon@bluedale.com.my', 'company' => 'Bluedale Media (M) Sdn. Bhd.']);
        $this->leave($bala, 'annual', '2026-06-16', '2026-06-16');
        $this->leave($bala, 'annual', '2026-06-19', '2026-06-19');

        $page = $this->actingAs($this->hr)->get(route('admin.leave-board.year', ['year' => 2026]))->assertOk();
        $page->assertSeeInOrder(['LEAVE SUMMARY - 2026', "*ALL LEAVE applied is subject to Management's approval", 'Updated as at: 14 December 2026',
            'No', 'NAME', 'JAN', 'MAC', 'JUNE', 'DEC', '2025 B/F', '2026 AL', 'ENT BTD', 'ALT', 'MCT', 'BIMSB', 'Join Date : 02.05.24', '16 &amp; 19 - AL'], false);
        $page->assertSee('*Send to AG Every Monday')->assertSee('AG Acknowledgement:')->assertSee('UL/MC : Medical Leave');
        $this->get(route('admin.leave-board.year', ['year' => 2026, 'print' => 1]))->assertOk()->assertSee('data-print', false)->assertDontSee('<script>', false);

        $response = $this->get(route('admin.leave-board.export', ['year' => 2026]))->assertOk();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $path = tempnam(sys_get_temp_dir(), 'ly');
        file_put_contents($path, $response->getFile()->getContent());
        $ws = IOFactory::load($path)->getActiveSheet();
        unlink($path);
        $this->assertSame('LEAVE SUMMARY - 2026', $ws->getCell('A1')->getValue());
        $this->assertSame(['No', 'NAME', 'JAN'], [$ws->getCell('A4')->getValue(), $ws->getCell('B4')->getValue(), $ws->getCell('C4')->getValue()]);
        $this->assertSame('MCT', $ws->getCell('S4')->getValue());
        $this->assertSame('BIMSB', $ws->getCell('B5')->getValue());
        $this->assertSame('s', $ws->getCell('B6')->getDataType()); // a name starting with "=" stays text
        $this->assertStringStartsWith('=HYPERLINK', $ws->getCell('B6')->getValue());
        $this->assertStringEndsWith("- UL\n16 & 19 - AL", $ws->getCell('H6')->getValue()); // no check-ins in the test, so UL days too
        $this->assertSame(14, (int) $ws->getCell('P6')->getValue());
        // Lyndon is in excel_excluded_emails? Either way the owners' rows say NO ENTITLEMENT, never numbers.
        foreach ($ws->getRowIterator(5) as $r) {
            if (str_contains((string) $ws->getCell('B'.$r->getRowIndex())->getValue(), 'Owner Two')) {
                $this->assertSame('NO ENTITLEMENT', $ws->getCell('O'.$r->getRowIndex())->getValue());
            }
        }
    }

    // ---------- unpaid leave (no check-in / check-out) ----------

    public function test_a_past_working_day_without_check_in_is_unpaid_leave_but_not_before_start_weekends_holidays_or_leave(): void
    {
        $bala = $this->employee('Bala', ['created_at' => '2026-12-02']);
        Holiday::create(['date' => '2026-12-08', 'name' => 'Holiday']);
        $this->checkIn($bala, '2026-12-03');
        $this->leave($bala, 'annual', '2026-12-04', '2026-12-04');

        $rows = app(DashboardService::class)->rows(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-14'), [])->where('user_id', $bala->id)->keyBy('date');
        $this->assertNotSame('absent', $rows['2026-12-01']['status']); // before the start date
        $this->assertSame('absent', $rows['2026-12-02']['status']);
        $this->assertSame('present', $rows['2026-12-03']['status']);
        $this->assertSame('on_leave', $rows['2026-12-04']['status']);
        $this->assertSame('off', $rows['2026-12-05']['status']);
        $this->assertSame('holiday', $rows['2026-12-08']['status']);
        $this->assertSame('not_checked_in', $rows['2026-12-14']['status']); // today is never decided before it ends
        $this->assertSame(UnpaidLeave::LABEL, \App\Support\Status::label('absent'));

        $unpaid = $this->board()->unpaid(Carbon::parse('2026-12-01'), Carbon::parse('2026-12-13'))[$bala->id];
        $this->assertSame(['2026-12-02', '2026-12-07', '2026-12-09', '2026-12-10', '2026-12-11'], $unpaid);
        $this->assertSame(5, $this->board()->board(2026)['rows']->firstWhere('user.id', $bala->id)['unpaid']);
        // Unpaid leave (UL, UL/MC) counts in UNPAID once applied for (pending too), also on future dates; annual does not.
        $this->leave($bala, 'unpaid', '2026-12-23', '2026-12-24');
        $this->leave($bala, 'medical_unpaid', '2026-12-28', '2026-12-28');
        $this->leave($bala, 'unpaid', '2026-12-29', '2026-12-29', 'pending');
        $this->leave($bala, 'annual', '2026-12-30', '2026-12-30', 'pending');
        $row = $this->board()->board(2026)['rows']->firstWhere('user.id', $bala->id);
        $this->assertSame(9, $row['unpaid']);
        $this->assertSame(['2026-12-23', '2026-12-24', '2026-12-28', '2026-12-29'], array_slice($row['unpaid_dates'], -4));
        // Owners (excel_excluded_emails) never scan: no unpaid days for them on the board or in the weekly email.
        $this->assertSame(0, $this->board()->board(2026)['rows']->firstWhere('user.id', $this->super->id)['unpaid']);

        $this->actingAs($bala)->get('/my-attendance?month=2026-12')->assertOk()->assertSee('Unpaid (no check-in / check-out)')->assertSee('data-testid="unpaid-explain"', false);
    }

    public function test_unpaid_leave_counts_only_from_the_date_set_in_admin_and_shows_in_the_month_cells(): void
    {
        $bala = $this->employee('Bala', ['created_at' => '2026-12-01']);
        $this->actingAs($this->hr)->post(route('admin.leave-board.unpaid-from'), ['unpaid_from' => '2026-12-09'])->assertSessionHasErrors('reason');
        $this->post(route('admin.leave-board.unpaid-from'), ['unpaid_from' => '2026-12-09', 'reason' => 'Start after briefing'])->assertSessionHasNoErrors();
        $this->assertSame('Start after briefing', AuditLog::where('action', 'settings.updated')->latest('id')->first()->reason);
        $this->get(route('admin.leave-board.rules'))->assertSee('value="2026-12-09"', false);

        $rows = app(DashboardService::class)->rows(Carbon::parse('2026-12-07'), Carbon::parse('2026-12-11'), [])->where('user_id', $bala->id)->keyBy('date');
        $this->assertSame('not_checked_in', $rows['2026-12-08']['status']); // before the date: not counted
        $this->assertSame('absent', $rows['2026-12-09']['status']);
        $row = $this->board()->board(2026)['rows']->firstWhere('user.id', $bala->id);
        $this->assertSame(3, $row['unpaid']); // 9, 10, 11 Dec
        $this->assertSame(['9, 10 & 11 - UL'], $row['cells'][12]);
        $this->get(route('admin.leave-board.year'))->assertSee('9, 10 &amp; 11 - UL', false);

        // The nightly close-day stores nothing for a day before the date.
        Carbon::setTestNow('2026-12-09 02:00:00');
        $this->artisan('attendance:close-day', ['--date' => '2026-12-08'])->assertSuccessful();
        $this->assertSame(0, AttendanceDay::where('user_id', $bala->id)->count());

        $this->post(route('admin.leave-board.unpaid-from'), ['unpaid_from' => '', 'reason' => 'Back to start dates']);
        $this->assertNull(Setting::get('unpaid_from'));
    }

    public function test_approving_leave_turns_stored_unpaid_days_into_leave_except_in_a_locked_pay_period(): void
    {
        $bala = $this->employee('Bala');
        foreach (['2026-11-30', '2026-12-07'] as $d) {
            AttendanceDay::create(['user_id' => $bala->id, 'work_date' => $d, 'status' => 'closed', 'day_status' => 'absent']);
        }
        PayPeriodLock::create(['period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'locked_by' => $this->hr->id, 'locked_at' => now(), 'snapshot' => []]);
        UnpaidLeave::forgetLocks();

        $service = app(LeaveService::class);
        $leave = $service->create(['user_id' => $bala->id, 'type' => 'annual', 'start_date' => '2026-11-30', 'end_date' => '2026-12-07', 'status' => 'approved'], $this->hr);
        $days = AttendanceDay::where('user_id', $bala->id)->pluck('day_status', 'work_date')->mapWithKeys(fn ($s, $d) => [substr($d, 0, 10) => $s]);
        $this->assertSame('absent', $days['2026-11-30']);  // locked: never changed
        $this->assertSame('on_leave', $days['2026-12-07']);

        $service->transition($leave, 'cancel', 'Plans changed', $this->hr);
        $this->assertSame('absent', AttendanceDay::where('user_id', $bala->id)->whereDate('work_date', '2026-12-07')->value('day_status'));
    }

    // ---------- report emails ----------

    public function test_weekly_leave_monitor_dry_run_send_once_force_and_content(): void
    {
        $bala = $this->employee('Bala', ['annual_leave_days' => 2]);
        $chen = $this->employee('Chen');
        $this->leave($chen, 'annual', '2026-12-15', '2026-12-16');
        $this->leave($bala, 'annual', '2026-12-21', '2026-12-21', 'pending');
        $this->checkIn($chen, '2026-12-07');

        $this->artisan('reports:weekly-leave --dry-run')->expectsOutputToContain('Would send to lyndon@bluedale.com.my, annie@bluedale.com.my, chang@bluedale.com.my')->assertSuccessful();
        Mail::assertNothingQueued();
        $this->assertSame(0, ReportRun::count());

        $this->artisan('reports:weekly-leave')->expectsOutputToContain('Queued 3 separate email(s)')->assertSuccessful();
        $this->artisan('reports:weekly-leave')->expectsOutputToContain('Already done today')->assertSuccessful();
        Mail::assertQueued(LeaveMonitorMail::class, 3); // one email per recipient
        $this->artisan('reports:weekly-leave --force')->assertSuccessful();
        Mail::assertQueued(LeaveMonitorMail::class, 6);
        $this->assertSame('sent', ReportRun::sole()->status);

        $content = app(ScheduledReportService::class)->content('weekly_leave');
        $this->assertSame([['name' => 'Chen', 'type' => 'Annual Leave', 'days' => '15 & 16 Dec']], $content['on_leave']);
        $this->assertSame('Bala', $content['pending'][0]['name']);
        $this->assertContains(['name' => 'Bala', 'balance' => 2], $content['low_balances']);
        $this->assertSame(['name' => 'Bala', 'count' => 5, 'days' => '7, 8, 9, 10 & 11 Dec'], collect($content['unpaid'])->firstWhere('name', 'Bala'));
        $this->assertSame(4, collect($content['unpaid'])->firstWhere('name', 'Chen')['count']);

        $html = (new LeaveMonitorMail($content))->render();
        $this->assertStringContainsString('On approved leave this week', $html);
        $this->assertStringContainsString(route('admin.leave-board.year', ['year' => 2026]), $html);
    }

    public function test_daily_attendance_email_attaches_the_excel_and_skips_weekends_and_holidays(): void
    {
        $bala = $this->employee('Bala');
        $chen = $this->employee('Chen');
        $dan = $this->employee('Dan');
        $this->checkIn($bala, '2026-12-14', '08:50:00');
        $this->leave($dan, 'sick', '2026-12-14', '2026-12-14');

        $this->artisan('reports:daily-attendance')->assertSuccessful();
        Mail::assertQueued(DailyAttendanceMail::class, function (DailyAttendanceMail $mail) {
            $r = $mail->report;
            $this->assertSame('09:15', $r['at']);
            $this->assertSame(['Bala'], array_column($r['in'], 'name'));
            $this->assertContains('Chen', $r['not_in']);
            $this->assertSame(['Dan'], $r['leave']);
            $path = tempnam(sys_get_temp_dir(), 'da');
            file_put_contents($path, base64_decode($r['attachment']));
            $book = IOFactory::load($path);
            unlink($path);
            $this->assertSame(['Daily', 'Monthly', 'Leave roster'], $book->getSheetNames());
            $this->assertSame('LEAVE SUMMARY - 2026', $book->getSheetByName('Leave roster')->getCell('A1')->getValue()); // cron, nobody logged in
            $this->assertCount(1, $mail->attachments());
            $html = $mail->render();
            $this->assertStringContainsString('snapshot at', $html);

            return true;
        });
        $this->assertSame([], Storage::disk('local')->allFiles()); // nothing written to disk

        Carbon::setTestNow('2026-12-19 09:10:00'); // Saturday
        $this->artisan('reports:daily-attendance')->expectsOutputToContain('Skipped: weekend')->assertSuccessful();
        Carbon::setTestNow('2026-12-25 09:10:00');
        Holiday::create(['date' => '2026-12-25', 'name' => 'Christmas']);
        $this->artisan('reports:daily-attendance')->expectsOutputToContain('Skipped: public holiday')->assertSuccessful();
        Mail::assertQueued(DailyAttendanceMail::class, 3);
        $this->assertSame(['sent', 'skipped', 'skipped'], ReportRun::orderBy('run_date')->pluck('status')->all());
    }

    public function test_reports_tab_shows_missing_runs_and_only_super_admin_can_send_now(): void
    {
        Carbon::setTestNow('2026-12-14 10:00:00');
        $page = $this->actingAs($this->hr)->get(route('admin.leave-reports.index'))->assertOk();
        $page->assertSee('data-testid="report-missing"', false)->assertSee('0 9 * * 1 cd /home/bluedale2/smart-attendance')->assertDontSee('Send now');
        $this->post(route('admin.leave-reports.send'), ['type' => 'weekly_leave'])->assertForbidden();

        $this->actingAs($this->super)->get(route('admin.leave-reports.index'))->assertSee('Send now');
        $this->post(route('admin.leave-reports.send'), ['type' => 'weekly_leave'])->assertSessionHas('status');
        Mail::assertQueued(LeaveMonitorMail::class, 3);
        $status = app(ScheduledReportService::class)->status('weekly_leave');
        $this->assertFalse($status['missing']);
        $this->assertSame('2026-12-21 09:00', $status['next']->format('Y-m-d H:i'));
        $this->assertTrue(app(ScheduledReportService::class)->status('daily_attendance')['missing']); // 09:10 run absent at 10:00
    }

    public function test_report_settings_need_a_reason_valid_emails_and_are_audited(): void
    {
        $data = ['report_weekly_recipients' => 'a@example.com, bad-address', 'report_daily_recipients' => 'b@example.com',
            'report_weekly_time' => '09:00', 'report_daily_time' => '09:10', 'leave_low_balance_days' => 3];
        $this->actingAs($this->hr)->post(route('admin.leave-reports.save'), $data + ['reason' => 'New HR'])->assertSessionHasErrors('report_weekly_recipients');
        $this->post(route('admin.leave-reports.save'), ['report_weekly_recipients' => 'a@example.com'] + $data)->assertSessionHasErrors('reason');
        $this->post(route('admin.leave-reports.save'), ['report_weekly_recipients' => 'a@example.com', 'reason' => 'New HR'] + $data)->assertSessionHasNoErrors();
        $this->assertSame(['a@example.com'], ScheduledReportService::recipients('weekly_leave'));
        $this->assertSame('New HR', AuditLog::where('action', 'settings.updated')->latest('id')->first()->reason);
    }

    // ---------- SOP videos ----------

    private static function box(string $type, string $payload): string
    {
        return pack('N', 8 + strlen($payload)).$type.$payload;
    }

    /** A tiny MP4 that passes the content check: ftyp, moov with an H.264 video and an AAC sound track, mdat. */
    public static function mp4(string $video = 'avc1', bool $moovFirst = true): string
    {
        $moov = self::box('moov', self::box('trak', self::box('hdlr', 'vide').self::box('stsd', $video))
            .self::box('trak', self::box('hdlr', 'soun').self::box('stsd', 'mp4a')));
        $mdat = self::box('mdat', str_repeat("\0", 3000));

        return self::box('ftyp', 'isom0000').($moovFirst ? $moov.$mdat : $mdat.$moov);
    }

    public function test_mp4_check_reads_the_content(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mp');
        foreach ([[self::mp4(), true], [self::mp4('hvc1'), false], ['not a video at all, just text', false], [self::box('ftyp', 'isom'), false]] as [$bytes, $ok]) {
            file_put_contents($path, $bytes);
            $this->assertSame($ok, Mp4Check::inspect($path)['ok']);
        }
        file_put_contents($path, self::mp4('avc1', false));
        $this->assertStringContainsString('fast start', Mp4Check::inspect($path)['note']);
        unlink($path);
    }

    public function test_sop_chunked_upload_resumes_validates_and_is_audited(): void
    {
        $bytes = self::mp4();
        $this->actingAs($this->hr);
        $token = $this->postJson(route('admin.sop-videos.upload'), ['name' => 'Fire drill.mp4', 'size' => strlen($bytes), 'title' => 'Fire drill'])->assertOk()->json('token');
        $chunk = function (int $offset, string $body) use (&$token) { // by reference: $token changes below
            return $this->call('POST', route('admin.sop-videos.upload.chunk', $token), [], [], [],
                ['HTTP_X_OFFSET' => (string) $offset, 'CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], $body);
        };

        $chunk(0, substr($bytes, 0, 1000))->assertOk()->assertJson(['offset' => 1000]);
        $chunk(0, substr($bytes, 0, 1000))->assertStatus(409)->assertJson(['offset' => 1000]); // replayed piece: told where to resume
        $this->getJson(route('admin.sop-videos.upload.status', $token))->assertJson(['offset' => 1000]);
        $this->actingAs($this->super)->getJson(route('admin.sop-videos.upload.status', $token))->assertForbidden(); // someone else's upload
        $this->actingAs($this->hr);
        $this->postJson(route('admin.sop-videos.upload.finish', $token))->assertStatus(422); // incomplete
        $token = $this->postJson(route('admin.sop-videos.upload'), ['name' => 'Fire drill.mp4', 'size' => strlen($bytes), 'title' => 'Fire drill'])->json('token');
        $chunk(0, substr($bytes, 0, 2000))->assertOk();
        $chunk(2000, substr($bytes, 2000))->assertOk()->assertJson(['offset' => strlen($bytes)]);
        $this->postJson(route('admin.sop-videos.upload.finish', $token))->assertOk();

        $video = SopVideo::sole();
        $this->assertSame('Fire drill', $video->title);
        $this->assertTrue($video->plays_on_iphone);
        $this->assertSame($bytes, Storage::disk('local')->get($video->path));
        $this->assertSame([], Storage::disk('local')->files('sop/tmp'));
        $this->assertSame(1, AuditLog::where('action', 'sop_video.added')->count());

        $bad = 'just some text';
        $token = $this->postJson(route('admin.sop-videos.upload'), ['name' => 'x.mp4', 'size' => strlen($bad)])->json('token');
        $chunk(0, $bad)->assertOk();
        $this->postJson(route('admin.sop-videos.upload.finish', $token))->assertStatus(422)->assertJsonFragment(['message' => 'This is not an MP4 video (export it from your phone or editor as MP4, H.264).']);
        $this->assertSame(1, SopVideo::count());
        $this->postJson(route('admin.sop-videos.upload'), ['name' => 'x.mov', 'size' => 10])->assertStatus(422);
        $this->actingAs($this->employee('Bala'))->postJson(route('admin.sop-videos.upload'), ['name' => 'x.mp4', 'size' => 10])->assertForbidden();
    }

    public function test_sop_admin_picks_from_folder_renames_hides_reorders_replaces_and_deletes(): void
    {
        Storage::disk('local')->put('sop/sop-1.mp4', self::mp4()); // R13 file: adopted
        Storage::disk('local')->put('sop/incoming/second.mp4', self::mp4());
        Storage::disk('local')->put('sop/incoming/new-first.mp4', self::mp4());
        $this->actingAs($this->hr)->get(route('admin.sop-videos.index'))->assertOk()->assertSee('SOP video 1')->assertSee('second.mp4')
            ->assertSee('upload_max_filesize');
        $legacy = SopVideo::sole();

        $this->post(route('admin.sop-videos.import'), ['file' => '../../.env'])->assertNotFound();
        $this->post(route('admin.sop-videos.import'), ['file' => 'second.mp4', 'title' => 'Second'])->assertSessionHasNoErrors();
        $second = SopVideo::where('title', 'Second')->sole();
        $this->assertFalse(Storage::disk('local')->exists('sop/incoming/second.mp4'));

        $this->post(route('admin.sop-videos.move', [$second, 'up']));
        $this->assertSame(['Second', 'SOP video 1'], SopVideo::orderBy('sort_order')->pluck('title')->all());

        $this->put(route('admin.sop-videos.update', $legacy), ['title' => 'Clock-in how-to']); // "active" unticked: hidden
        $this->assertFalse($legacy->fresh()->active);
        $this->actingAs($this->employee('Bala'))->get('/sop')->assertSee('Second')->assertDontSee('Clock-in how-to');
        $this->get(route('sop.video', $legacy))->assertNotFound();      // hidden from staff
        $this->actingAs($this->hr)->get(route('sop.video', $legacy))->assertOk(); // HR can still preview

        $oldPath = $second->path;
        $this->post(route('admin.sop-videos.import'), ['file' => 'new-first.mp4', 'replace' => $second->id])->assertSessionHasNoErrors();
        $this->assertFalse(Storage::disk('local')->exists($oldPath));
        $this->assertSame('Second', $second->fresh()->title);

        $this->delete(route('admin.sop-videos.destroy', $second))->assertSessionHasErrors('reason');
        $this->delete(route('admin.sop-videos.destroy', $second), ['reason' => 'Out of date'])->assertSessionHasNoErrors();
        $this->assertFalse(SopVideo::whereKey($second->id)->exists());
        $this->assertSame(['sop_video.added', 'sop_video.reordered', 'sop_video.updated', 'sop_video.replaced', 'sop_video.deleted'],
            AuditLog::where('action', 'like', 'sop_video.%')->orderBy('id')->pluck('action')->all());
    }
}
