<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\LoanRequest;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\LoanService;
use Database\Seeders\AssetSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

/**
 * Month Excel (file name, Printed row, No. column, excluded emails, red absent days) and archiving employees.
 * "Today" is Wednesday 2026-12-09. Default schedule Mon-Fri. 2026-12-03 is a public holiday.
 */
class ExcelExportAndArchiveTest extends TestCase
{
    use RefreshDatabase;

    private User $annie;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, AssetSeeder::class]);
        WorkSchedule::create(['name' => 'Office', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Holiday::create(['date' => '2026-12-03', 'name' => 'Test holiday']);
        Carbon::setTestNow('2026-12-09 15:00:00');
        $this->annie = $this->person('Annie', 'Super Admin', 'annie@bluedale.com.my');
        $this->hr = $this->person('Hr Person', 'HR Admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $name, string $role = 'Employee', ?string $email = null): User
    {
        $u = User::factory()->create(array_filter(['name' => $name, 'email' => $email, 'employee_id' => 'E-'.$name]))->assignRole($role);
        $u->forceFill(['created_at' => '2026-11-01 08:00:00'])->save(); // joined before the month

        return $u;
    }

    private function checkIn(User $u, string $date): void
    {
        $day = AttendanceDay::create(['user_id' => $u->id, 'work_date' => $date, 'opened_at' => "$date 08:55:00", 'status' => 'open',
            'day_status' => 'present', 'expected_end_at' => "$date 18:00:00"]);
        $rec = AttendanceRecord::create(['user_id' => $u->id, 'attendance_day_id' => $day->id, 'type' => 'in',
            'server_time' => "$date 08:55:00", 'status' => 'present_on_time']);
        // A full day: a check-in without a check-out would be unpaid leave once the working hours are over.
        $out = AttendanceRecord::create(['user_id' => $u->id, 'attendance_day_id' => $day->id, 'type' => 'out',
            'server_time' => "$date 18:05:00", 'status' => 'checked_out']);
        $day->update(['check_in_record_id' => $rec->id, 'check_out_record_id' => $out->id]);
    }

    private function sheet(User $as, string $month = '2026-12'): array
    {
        $response = $this->actingAs($as)->get("/admin/attendance/export-month?format=xlsx&month=$month")->assertOk();
        $book = IOFactory::load($response->baseResponse->getFile()->getPathname());
        $this->assertSame(['Daily', 'Monthly', 'Leave roster'], $book->getSheetNames());

        return [$book->getSheetByName('Monthly'), $response->headers->get('content-disposition'), $book->getSheetByName('Daily')];
    }

    /** Row number of $name (column B) and the In column letter of day $dd. */
    private function find(Worksheet $sheet, string $name): int
    {
        foreach (range(1, $sheet->getHighestRow()) as $r) {
            $v = (string) $sheet->getCell("B$r")->getValue(); // "Employee ID - Name" (or the name when there is no ID)
            if ($v === $name || str_ends_with($v, ' - '.$name)) {
                return $r;
            }
        }

        return 0;
    }

    private function dayCol(int $dd): string
    {
        return Coordinate::stringFromColumnIndex(4 + 2 * ($dd - 1)); // after No., Employee ID - Name, Department
    }

    private function isRed(Worksheet $sheet, string $cell): bool
    {
        return $sheet->getStyle($cell)->getFill()->getStartColor()->getRGB() === 'FECACA';
    }

    public function test_month_excel_name_printed_row_numbering_exclusions_and_red_absent_days(): void
    {
        $lyndon = $this->person('Lyndon', 'Employee', 'lyndon@bluedale.com.my');
        $aisha = $this->person('Aisha');
        $bala = $this->person('Bala');             // never checks in: the seeded absent employee
        $this->checkIn($aisha, '2026-12-01');
        $this->checkIn($this->annie, '2026-12-01');
        $this->checkIn($lyndon, '2026-12-01');
        Leave::create(['user_id' => $aisha->id, 'type' => 'annual', 'start_date' => '2026-12-02', 'end_date' => '2026-12-02', 'status' => 'approved']);

        [$sheet, $disposition] = $this->sheet($this->hr);

        $this->assertStringContainsString('BGOC-attendance-December-2026-09-Dec-2026.xlsx', $disposition);
        $this->assertSame('Printed: 09 Dec 2026', $sheet->getCell('A2')->getValue());
        $this->assertTrue($sheet->getStyle('A2')->getFont()->getBold());
        $this->assertSame('No.', $sheet->getCell('A5')->getValue());
        $this->assertSame('D7', $sheet->getFreezePane());

        // Only Aisha and Bala (Annie, Lyndon excluded; HR has no attendance): numbered 1..2, no gaps.
        $this->assertSame(0, $this->find($sheet, 'Annie'));
        $this->assertSame(0, $this->find($sheet, 'Lyndon'));
        $a = $this->find($sheet, 'Aisha');
        $b = $this->find($sheet, 'Bala');
        $this->assertSame([7, 8], [$a, $b]);
        $this->assertSame([1, 2], [$sheet->getCell("A$a")->getValue(), $sheet->getCell("A$b")->getValue()]);
        $totals = collect(range(9, $sheet->getHighestRow()))->mapWithKeys(fn ($r) => [(string) $sheet->getCell("A$r")->getValue() => $sheet->getCell("D$r")->getValue()]); // label over A:C, number in D
        $this->assertSame(2, $totals['Total: Employees']);
        $this->assertSame(1, $totals['Total: Days present (all employees)']);   // Annie's / Lyndon's days not counted

        // Bala: red on past working days 1, 2, 4, 7, 8 (both In and Out); not on the holiday (3), weekend (5, 6),
        // today (9) or the future (10, 31).
        foreach ([1, 2, 4, 7, 8] as $dd) {
            $c = $this->dayCol($dd);
            $out = Coordinate::stringFromColumnIndex(Coordinate::columnIndexFromString($c) + 1);
            $this->assertTrue($this->isRed($sheet, "$c$b"), "day $dd");
            $this->assertTrue($this->isRed($sheet, "$out$b"), "day $dd out");
            $this->assertSame('991B1B', $sheet->getStyle("$c$b")->getFont()->getColor()->getRGB());
        }
        foreach ([3, 5, 6, 9, 10, 31] as $dd) {
            $this->assertFalse($this->isRed($sheet, $this->dayCol($dd).$b), "day $dd");
        }
        // Aisha: present on 1, leave on 2: not red; absent on 4: red. Only that cell, not the whole column.
        $this->assertFalse($this->isRed($sheet, $this->dayCol(1).$a));
        $this->assertFalse($this->isRed($sheet, $this->dayCol(2).$a));
        $this->assertTrue($this->isRed($sheet, $this->dayCol(4).$a));
        $this->assertFalse($this->isRed($sheet, $this->dayCol(4).'5'));

        // CSV: same numbering and exclusions, Printed line, no styling.
        $csv = $this->actingAs($this->hr)->get('/admin/attendance/export-month?format=csv&month=2026-12')->assertOk();
        $this->assertStringContainsString('BGOC-attendance-December-2026-09-Dec-2026.csv', $csv->headers->get('content-disposition'));
        $text = $csv->streamedContent();
        $this->assertStringContainsString('"Printed: 09 Dec 2026"', $text);
        $this->assertStringContainsString("1,\"E-Aisha - Aisha\",", $text); // Employee ID - Name
        $this->assertStringContainsString("2,\"E-Bala - Bala\",", $text);
        $this->assertStringNotContainsString('Annie', $text);
        $this->assertStringNotContainsString('Lyndon', $text);

        // Web pages still show Annie and Lyndon.
        $this->actingAs($this->hr)->get('/admin/attendance?from=2026-12-01&to=2026-12-09')->assertOk()->assertSee('Annie')->assertSee('Lyndon');
        $this->actingAs($this->hr)->get('/admin/employees')->assertOk()->assertSee('Annie')->assertSee('Lyndon');
    }

    public function test_daily_tab_is_in_arrival_order_numbered_without_excluded_people_and_red_only_for_absent(): void
    {
        $lyndon = $this->person('Lyndon', 'Employee', 'lyndon@bluedale.com.my');
        $early = $this->person('Zara Early');
        $late = $this->person('Adam Late');
        $tie1 = $this->person('Tie B');
        $tie2 = $this->person('Tie A');
        $this->person('Nobody');                  // no check-in on a past working day: Absent, red
        $onLeave = $this->person('Leave Person');
        Leave::create(['user_id' => $onLeave->id, 'type' => 'sick', 'start_date' => '2026-11-30', 'end_date' => '2026-11-30', 'status' => 'approved']);
        $at = function (User $u, string $time) {
            $this->checkIn($u, '2026-11-30');
            AttendanceRecord::where('user_id', $u->id)->update(['server_time' => "2026-11-30 $time"]);
        };
        $at($late, '09:42:00');
        AttendanceDay::where('user_id', $late->id)->update(['day_status' => 'late']);
        $at($early, '08:01:00');
        $at($tie1, '08:30:00');
        $at($tie2, '08:30:00');
        $at($lyndon, '07:00:00');
        $at($this->annie, '07:30:00');

        // November is a past month: the Daily tab shows its last day (Monday 30 Nov).
        [, , $daily] = $this->sheet($this->hr, '2026-11');
        $this->assertSame('Printed: 09 Dec 2026', $daily->getCell('A2')->getValue());
        $this->assertTrue($daily->getStyle('A2')->getFont()->getBold());
        $this->assertStringContainsString('Mon 30 Nov 2026', (string) $daily->getCell('A1')->getValue());
        $head = $this->find($daily, 'Employee ID - Name');
        $this->assertSame(['No.', 'Employee ID - Name', 'First check-in', 'Check-out', 'Late', 'Status'],
            $daily->rangeToArray("A$head:F$head")[0]);
        $rows = collect($daily->rangeToArray('A'.($head + 1).':F'.($head + 6)));
        // Earliest first, minute ties by name, then no check-in (not checked in / absent before leave).
        $this->assertSame(['E-Zara Early - Zara Early', 'E-Tie A - Tie A', 'E-Tie B - Tie B', 'E-Adam Late - Adam Late', 'E-Nobody - Nobody', 'E-Leave Person - Leave Person'], $rows->pluck(1)->all());
        $this->assertSame([1, 2, 3, 4, 5, 6], $rows->pluck(0)->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['no', 'no', 'no', 'yes, 42 min', '', ''], $rows->pluck(4)->map(fn ($v) => (string) $v)->all());
        $this->assertSame(['Present', 'Present', 'Present', 'Late', 'Unpaid leave (no check-in / check-out)', 'On leave'], $rows->pluck(5)->all());
        $this->assertSame(0, $this->find($daily, 'Annie'));
        $this->assertSame(0, $this->find($daily, 'Lyndon'));
        // Red: only the Status cell of the absent row.
        $this->assertTrue($this->isRed($daily, 'F'.($head + 5)));
        $this->assertSame('991B1B', $daily->getStyle('F'.($head + 5))->getFont()->getColor()->getRGB());
        $this->assertFalse($this->isRed($daily, 'B'.($head + 5)));
        $this->assertFalse($this->isRed($daily, 'F'.($head + 6)));
        $this->assertFalse($this->isRed($daily, 'F'.($head + 4)));

        // Current month: today (Wed 9 Dec), nobody red yet (the day is not over).
        [, , $today] = $this->sheet($this->hr);
        $this->assertStringContainsString('Wed 09 Dec 2026', (string) $today->getCell('A1')->getValue());
        $h = $this->find($today, 'Name');
        foreach (range($h + 1, $h + 6) as $r) {
            $this->assertFalse($this->isRed($today, "F$r"));
        }
    }

    public function test_range_export_uses_the_start_month_in_its_name_and_excludes_the_same_people(): void
    {
        $this->checkIn($this->annie, '2026-11-30');
        $this->checkIn($this->person('Aisha'), '2026-11-30');
        $r = $this->actingAs($this->hr)->get('/admin/attendance/export?format=csv&from=2026-11-30&to=2026-12-02')->assertOk();

        $this->assertStringContainsString('BGOC-attendance-November-2026-09-Dec-2026.csv', $r->headers->get('content-disposition'));
        $text = $r->streamedContent();
        $this->assertStringContainsString('Aisha', $text);
        $this->assertStringNotContainsString('Annie', $text);
    }

    public function test_only_super_admin_can_archive_and_it_is_audited(): void
    {
        $bala = $this->person('Bala');

        $this->actingAs($this->hr)->get("/admin/employees/{$bala->id}/archive")->assertForbidden();
        $this->actingAs($this->hr)->post("/admin/employees/{$bala->id}/archive")->assertForbidden();
        $this->actingAs($this->hr)->get('/admin/employees')->assertDontSee("/admin/employees/{$bala->id}/archive");
        $this->assertNull($bala->fresh()->archived_at);

        $this->actingAs($this->annie)->get('/admin/employees')->assertSee("/admin/employees/{$bala->id}/archive");
        $this->actingAs($this->annie)->get("/admin/employees/{$bala->id}/archive")->assertOk()->assertSee('Bala');
        $this->actingAs($this->annie)->post("/admin/employees/{$bala->id}/archive", ['reason' => 'Resigned'])
            ->assertRedirect('/admin/employees');

        $this->assertNotNull($bala->fresh()->archived_at);
        $this->assertSame('active', $bala->fresh()->status);           // status untouched: no face-data deletion scheduled
        $this->assertNull($bala->fresh()->biometric_delete_after);
        $log = AuditLog::where('action', 'employee.archived')->sole();
        $this->assertSame([$this->annie->id, $bala->id, 'Resigned'], [$log->actor_id, $log->subject_id, $log->reason]);
        $this->actingAs($this->annie)->get('/admin/employees')->assertDontSee('E-Bala');
        $this->actingAs($this->annie)->get('/admin/employees/archived')->assertOk()->assertSee('Bala');
        $this->actingAs($this->hr)->get('/admin/employees/archived')->assertForbidden();

        // Restore (Super Admin only).
        $this->actingAs($this->hr)->post("/admin/employees/{$bala->id}/restore")->assertForbidden();
        $this->actingAs($this->annie)->post("/admin/employees/{$bala->id}/restore")->assertRedirect('/admin/employees/archived');
        $this->assertNull($bala->fresh()->archived_at);
    }

    public function test_archive_is_blocked_by_open_loans_self_and_last_super_admin(): void
    {
        $bala = $this->person('Bala');
        $req = LoanRequest::create(['user_id' => $bala->id, 'status' => 'approved']);
        $loan = $req->loans()->create(['asset_id' => Asset::first()->id, 'user_id' => $bala->id,
            'date_out' => '2026-12-08', 'expected_return' => '2026-12-12', 'status' => 'approved']);

        $this->actingAs($this->annie)->get("/admin/employees/{$bala->id}/archive")->assertSee('open loans or pending loan requests');
        $this->actingAs($this->annie)->from("/admin/employees/{$bala->id}/archive")
            ->post("/admin/employees/{$bala->id}/archive")->assertSessionHasErrors('archive');
        $this->assertNull($bala->fresh()->archived_at);

        $loan->update(['status' => 'returned', 'returned_on' => '2026-12-09']);
        LoanRequest::create(['user_id' => $bala->id, 'status' => 'pending']);
        $this->actingAs($this->annie)->post("/admin/employees/{$bala->id}/archive")->assertSessionHasErrors('archive');

        // Self, and the last Super Admin (a second Super Admin cannot remove the only other one either).
        $this->actingAs($this->annie)->post("/admin/employees/{$this->annie->id}/archive")->assertSessionHasErrors('archive');
        $other = $this->person('Other Super', 'Super Admin');
        $this->actingAs($this->annie)->post("/admin/employees/{$other->id}/archive")->assertRedirect('/admin/employees');
        $this->assertNotNull($other->fresh()->archived_at);
        $this->assertNull($this->annie->fresh()->archived_at);
    }

    public function test_archived_user_cannot_log_in_and_old_months_keep_them_until_the_archive_date(): void
    {
        $bala = $this->person('Bala');
        $this->checkIn($bala, '2026-12-01');
        $this->actingAs($this->annie)->post("/admin/employees/{$bala->id}/archive")->assertRedirect();
        $bala->forceFill(['archived_at' => '2026-12-04 17:00:00'])->save(); // left on Friday the 4th

        auth()->logout();
        $this->post('/login', ['email' => $bala->email, 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->actingAs($bala)->get('/dashboard')->assertRedirect('/login'); // an open session is ended too

        // December Excel: Bala is still there with the check-in; red up to the 4th only.
        [$sheet] = $this->sheet($this->annie);
        $b = $this->find($sheet, 'Bala');
        $this->assertGreaterThan(0, $b);
        $this->assertSame('08:55', $sheet->getCell($this->dayCol(1).$b)->getValue());
        $this->assertTrue($this->isRed($sheet, $this->dayCol(2).$b));
        $this->assertTrue($this->isRed($sheet, $this->dayCol(4).$b));
        $this->assertFalse($this->isRed($sheet, $this->dayCol(7).$b));   // after the archive date
        $this->assertFalse($this->isRed($sheet, $this->dayCol(8).$b));

        // January (after the archive): not listed. Today's attendance page: not listed.
        [$jan] = $this->sheet($this->annie, '2027-01');
        $this->assertSame(0, $this->find($jan, 'Bala'));
        $this->actingAs($this->annie)->get('/admin/attendance')->assertDontSee('E-Bala');
    }

    public function test_archived_approvers_get_no_loan_emails_unless_listed_as_extra_address(): void
    {
        $approver = $this->person('Approver Two', 'HR Admin');
        $loans = app(LoanService::class);
        $this->assertTrue($loans->approvers()->contains($approver));

        $approver->forceFill(['archived_at' => now()])->save();
        $this->assertFalse($loans->approvers()->contains($approver));
        $this->assertArrayNotHasKey(strtolower($approver->email), $loans->approvalMailTo());

        \App\Models\Setting::put('loan_notify_emails', $approver->email);
        $this->assertArrayHasKey(strtolower($approver->email), $loans->approvalMailTo()); // the configured list still wins
    }
}
