<?php

namespace Tests\Feature;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\ExportLog;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\DashboardService;
use App\Services\ReportService;
use Illuminate\Support\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** "Today" is Tuesday 2026-12-15. Default schedule 09:00-18:00 Mon-Fri. 2026-12-13 is a Sunday. */
class AttendanceMonthPrintTest extends TestCase
{
    use RefreshDatabase;

    private Department $sales;

    private Department $ops;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        $this->sales = Department::create(['name' => 'Sales']);
        $this->ops = Department::create(['name' => 'Ops']);
        Carbon::setTestNow('2026-12-15 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $name, ?Department $dept = null, string $role = 'Employee'): User
    {
        return User::factory()->create(['name' => $name, 'department_id' => ($dept ?? $this->sales)->id, 'employee_id' => 'E-'.$name.'-'.Str::random(3)])->assignRole($role);
    }

    private function viewer(string $role = 'HR Admin'): User
    {
        return User::factory()->create(['name' => 'Zz '.$role])->assignRole($role); // HR / Super Admin also scan: they are in the grid too
    }

    /** A stored day with check-in / check-out records and attempts (with a GPS reading and face score, which must never be printed). */
    private function day(User $user, string $date, string $status, ?string $in, ?string $out = null, string $inStatus = 'present_on_time', ?int $minutes = null): AttendanceDay
    {
        $day = AttendanceDay::create(['user_id' => $user->id, 'work_date' => $date, 'opened_at' => "$date ".($in ?? '00:00:00'),
            'status' => $out ? 'closed' : 'open', 'day_status' => $status, 'expected_end_at' => "$date 18:00:00",
            'total_minutes' => $minutes ?? ($out ? 545 : null)]);
        if ($in) {
            $attempt = AttendanceAttempt::create(['user_id' => $user->id, 'nonce' => 'n', 'type' => 'in', 'server_time' => "$date $in",
                'final_result' => $inStatus, 'location_result' => 'location_verified', 'distance_m' => 2.5, 'accuracy_m' => 4,
                'face_result' => 'face_verified', 'face_score' => 0.9137, 'liveness_result' => 'liveness_passed', 'liveness_score' => 0.8844]);
            $attempt->gpsReadings()->create(['latitude' => 3.1390123, 'longitude' => 101.6869456, 'accuracy_m' => 4, 'distance_m' => 2.5, 'created_at' => now()]);
            $rec = AttendanceRecord::create(['user_id' => $user->id, 'attendance_day_id' => $day->id, 'attempt_id' => $attempt->id,
                'type' => 'in', 'server_time' => "$date $in", 'status' => $inStatus]);
            $day->update(['check_in_record_id' => $rec->id]);
        }
        if ($out) {
            $attempt = AttendanceAttempt::create(['user_id' => $user->id, 'nonce' => 'n', 'type' => 'out', 'server_time' => "$date $out",
                'final_result' => 'checked_out', 'location_result' => 'location_verified', 'face_result' => 'face_verified', 'liveness_result' => 'liveness_passed']);
            $rec = AttendanceRecord::create(['user_id' => $user->id, 'attendance_day_id' => $day->id, 'attempt_id' => $attempt->id,
                'type' => 'out', 'server_time' => "$date $out", 'status' => 'checked_out']);
            $day->update(['check_out_record_id' => $rec->id, 'closed_at' => "$date $out"]);
        }

        return $day;
    }

    /** Rows of a CSV download (header block, table, totals). */
    private function csv(User $as, string $url): array
    {
        $response = $this->actingAs($as)->get($url)->assertOk();
        $lines = preg_split('/\R/', rtrim($response->streamedContent(), "\r\n")); // CSV is streamed

        // The sheet pads every row to the widest one: drop trailing empty cells.
        return array_map(function ($line) {
            $row = str_getcsv($line);
            while ($row !== [] && end($row) === '') {
                array_pop($row);
            }

            return $row;
        }, $lines);
    }

    private function rowFor(array $csv, string $name, ?string $date = null): array
    {
        foreach ($csv as $row) {
            // The month export starts with "No.", so "Employee ID - Name" is in the second column there.
            if ((in_array($name, [$row[0] ?? null, $row[1] ?? null], true) || str_ends_with((string) ($row[1] ?? ''), ' - '.$name))
                && ($date === null || in_array($date, $row, true))) {
                return $row;
            }
        }
        $this->fail("No row for $name $date");
    }

    private function headerRow(array $csv): array
    {
        foreach ($csv as $row) {
            if (in_array($row[0] ?? null, ['Employee', 'No.'], true)) {
                return $row;
            }
        }
        $this->fail('No header row');
    }

    // ---------- BUG CHECK: each date shows its own data ----------

    /** Different times every day, Sunday included: no day may repeat another, and the Dates line must be the real range. */
    public function test_each_date_shows_its_own_times_in_range_export_and_month_print(): void
    {
        $aisha = $this->person('Aisha');
        $times = ['2026-12-07' => ['08:51', '18:01'], '2026-12-08' => ['09:02', '18:12'], '2026-12-09' => ['08:47', '17:59'],
            '2026-12-10' => ['08:33', '18:20'], '2026-12-11' => ['09:15', '18:30'], '2026-12-13' => ['10:15', '13:05']]; // 12th: nothing
        foreach ($times as $date => [$in, $out]) {
            $this->day($aisha, $date, $in > '09:10' ? 'late' : 'present', "$in:00", "$out:00");
        }
        $hr = $this->viewer();

        $csv = $this->csv($hr, '/admin/attendance/export?format=csv&from=2026-12-07&to=2026-12-13');
        $this->assertContains(['Dates', '2026-12-07 to 2026-12-13'], $csv);
        foreach ($times as $date => [$in, $out]) {
            $row = $this->rowFor($csv, 'Aisha', $date);
            $this->assertSame([$in, $out], [$row[4], $row[5]], $date);
        }
        $saturday = $this->rowFor($csv, 'Aisha', '2026-12-12');
        $this->assertSame(['', ''], [$saturday[4] ?? '', $saturday[5] ?? '']);

        $grid = app(DashboardService::class)->month([], Carbon::parse('2026-12-01'), app(ReportService::class));
        $cells = $grid['employees']->firstWhere('name', 'Aisha')['cells'];
        foreach ($times as $date => [$in, $out]) {
            $this->assertSame([$in, $out], [$cells[$date]['in'], $cells[$date]['out']], $date);
        }
        $this->assertNull($cells['2026-12-12']['in']);
        $this->assertTrue($cells['2026-12-13']['shade']);  // Sunday: shaded, still shows the real times
        $this->assertFalse($cells['2026-12-07']['shade']);
    }

    // ---------- Task 1: monthly print ----------

    public function test_print_shows_the_whole_month_with_marks_header_and_legend(): void
    {
        $aisha = $this->person('Aisha');
        $this->day($aisha, '2026-12-01', 'present', '08:55:00', '18:00:00');
        $this->day($aisha, '2026-12-14', 'late', '09:40:00', '18:10:00', 'present_late');
        $bala = $this->person('Bala', $this->ops);
        Leave::create(['user_id' => $bala->id, 'type' => 'annual', 'start_date' => '2026-12-02', 'end_date' => '2026-12-02', 'status' => 'approved']);
        Holiday::create(['date' => '2026-12-25', 'name' => 'Christmas']);
        $hr = $this->viewer();

        $html = $this->actingAs($hr)->get('/admin/attendance/print?month=2026-12')->assertOk()
            ->assertSee('Monthly attendance · December 2026')->assertSee('01 Dec 2026 to 31 Dec 2026')
            ->assertSee('All employees')->assertSee('Generated 15 Dec 2026 12:00')
            ->assertSee('@page { size: A4 landscape', false)->assertSee('display: table-header-group', false)
            ->assertSee('break-inside: avoid', false)
            ->assertSee('top = check-in, bottom = check-out')->assertSee('L = leave')
            ->getContent();

        preg_match('/<thead>(.*?)<\/thead>/s', $html, $head);
        $this->assertSame(31, preg_match_all('/<th class="d[^"]*">\d+<br>/', $head[1]));
        $this->assertSame(1, preg_match('/<th class="who">Employee ID - Name<\/th>\s*<th class="who">Department<\/th>/', $head[1]));
        $this->assertStringContainsString('<td class="who">'.e($aisha->employee_id).' - Aisha</td>', $html); // easier to read when printed
        $this->assertSame('Aisha', User::labelOf(null, 'Aisha'));                                      // no ID: just the name
        $this->assertSame(1, preg_match('/Present<\/th>\s*<th class="sum">Late<\/th>\s*<th class="sum">Absent<\/th>\s*<th class="sum">Leave<\/th>/', $head[1]));

        $this->assertMatchesRegularExpression('/<span>08:55<\/span><span>18:00<\/span>/', $html);
        $this->assertMatchesRegularExpression('/<span>09:40<\/span><span>18:10<\/span>/', $html);
        $this->assertMatchesRegularExpression('/<td class="d shade">\s*<span class="mark">L<\/span>/', $html);
        $this->assertMatchesRegularExpression('/<td class="d shade">\s*<span class="mark">H<\/span>/', $html);
        $this->assertSame(2, substr_count($html, '<span class="mark">H</span>'));   // both employees on Christmas (the HR viewer has no data: left out)
        $this->assertStringContainsString('Unpaid leave days (no check-in / check-out)', $html);
        $this->assertStringContainsString('Back to attendance', $html);

        $log = ExportLog::latest('id')->firstOrFail();
        $this->assertSame(['print', ['attendance_month'], 2], [$log->format, $log->log_types, $log->row_count]);
    }

    public function test_print_defaults_to_the_current_month_and_handles_february(): void
    {
        $this->person('Aisha');
        $hr = $this->viewer();

        $this->actingAs($hr)->get('/admin/attendance/print')->assertOk()->assertSee('December 2026');
        $html = $this->actingAs($hr)->get('/admin/attendance/print?month=2027-02')->assertOk()->assertSee('February 2027')->getContent();
        preg_match('/<thead>(.*?)<\/thead>/s', $html, $head);
        $this->assertSame(28, preg_match_all('/<th class="d[^"]*">\d+<br>/', $head[1]));
    }

    public function test_print_and_month_export_contain_no_biometrics_coordinates_or_paths(): void
    {
        $this->day($this->person('Aisha'), '2026-12-01', 'present', '08:55:00', '18:00:00');
        $hr = $this->viewer('Super Admin');

        $outputs = [
            $this->actingAs($hr)->get('/admin/attendance/print?month=2026-12')->getContent(),
            implode("\n", array_map(fn ($r) => implode(',', $r), $this->csv($hr, '/admin/attendance/export-month?format=csv&month=2026-12'))),
        ];
        foreach ($outputs as $out) {
            foreach (['3.139', '101.68', '0.91', '0.88', 'selfie', 'storage/', 'photo', 'embedding', '.jpg'] as $bad) {
                $this->assertStringNotContainsStringIgnoringCase($bad, $out);
            }
        }
    }

    public function test_month_excel_has_separate_in_and_out_columns_and_the_summary(): void
    {
        $aisha = $this->person('Aisha');
        $this->day($aisha, '2026-12-07', 'present', '08:51:00', '18:01:00');
        Leave::create(['user_id' => $aisha->id, 'type' => 'annual', 'start_date' => '2026-12-08', 'end_date' => '2026-12-08', 'status' => 'approved']);
        $csv = $this->csv($this->viewer(), '/admin/attendance/export-month?format=csv&month=2026-12');

        $header = $this->headerRow($csv);
        $this->assertSame(3 + 31 * 2 + 4, count($header));
        $this->assertSame(['No.', 'Employee ID - Name', 'Department'], array_slice($header, 0, 3));
        $this->assertSame(['07 Mon In', '07 Mon Out'], array_slice($header, 3 + 6 * 2, 2));
        $this->assertSame(['Present', 'Late', 'Unpaid (UL)', 'Leave'], array_slice($header, -4));
        $row = $this->rowFor($csv, 'Aisha');
        $this->assertSame($aisha->employee_id.' - Aisha', $row[1]);
        $this->assertSame(['08:51', '18:01', 'L', ''], array_slice($row, 3 + 6 * 2, 4));
        $this->assertContains(['Month', 'December 2026'], $csv);
        $this->assertContains(['Total: Employees', '1'], $csv); // Aisha (the HR viewer has no attendance: left out)
        $xlsx = $this->actingAs($this->viewer())->get('/admin/attendance/export-month?format=xlsx&month=2026-12')->assertOk();
        // Same URL every day: never cached, or yesterday's file comes back (seen live on 15 Dec 2026).
        $this->assertStringContainsString('no-store', $xlsx->headers->get('Cache-Control'));
        $this->actingAs($this->viewer())->get('/admin/attendance/export-month?format=pdf&month=2026-12')->assertSessionHasErrors('format');
    }

    public function test_month_excel_is_a_coloured_table(): void
    {
        $aisha = $this->person('Aisha');
        $this->day($aisha, '2026-12-07', 'present', '08:51:00', '18:01:00');
        Leave::create(['user_id' => $aisha->id, 'type' => 'annual', 'start_date' => '2026-12-08', 'end_date' => '2026-12-08', 'status' => 'approved']);
        Holiday::create(['date' => '2026-12-25', 'name' => 'Christmas']);
        $response = $this->actingAs($this->viewer())->get('/admin/attendance/export-month?format=xlsx&month=2026-12')->assertOk();
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($response->baseResponse->getFile()->getPathname())->getSheetByName('Monthly');

        $top = 5;  // title, Printed, Generated, Month, then two header rows
        $head = 6;
        $this->assertSame('No.', $sheet->getCell("A{$top}")->getValue());
        $this->assertSame('Employee ID - Name', $sheet->getCell("B{$top}")->getValue());
        $this->assertTrue($sheet->getCell("B{$top}")->isMergeRangeValueCell());
        $this->assertSame(['In', 'Out'], [$sheet->getCell("D{$head}")->getValue(), $sheet->getCell("E{$head}")->getValue()]);
        $this->assertSame('01 Tue', $sheet->getCell("D{$top}")->getValue());
        $this->assertArrayHasKey("D{$top}:E{$top}", $sheet->getMergeCells());
        $this->assertSame('3730A3', $sheet->getStyle("A{$top}")->getFill()->getStartColor()->getRGB());
        $this->assertSame('3730A3', $sheet->getStyle("D{$head}")->getFill()->getStartColor()->getRGB());
        $this->assertTrue($sheet->getStyle("A{$top}")->getFont()->getBold());
        $this->assertSame('D'.($head + 1), $sheet->getFreezePane());
        // Labels no longer cut by the narrow "No." column: "Generated: ..." in A, totals over A:C with the number in D.
        $this->assertStringStartsWith('Generated: ', (string) $sheet->getCell('A3')->getValue());
        $this->assertSame('Month: December 2026', $sheet->getCell('A4')->getValue());
        $total = collect(range($head, $sheet->getHighestRow()))->first(fn ($r) => $sheet->getCell("A{$r}")->getValue() === 'Total: Employees');
        $this->assertArrayHasKey("A{$total}:C{$total}", $sheet->getMergeCells());
        $this->assertSame(1, (int) $sheet->getCell("D{$total}")->getValue());
        $this->assertNotSame('', $sheet->getAutoFilter()->getRange());

        $aishaRow = collect(range($head + 1, $head + 2))->first(fn ($r) => $sheet->getCell("B{$r}")->getValue() === $aisha->employee_id.' - Aisha');
        $labels = $sheet->rangeToArray("A{$top}:BW{$top}")[0];   // day labels sit on the In column of each pair
        $col = fn (string $label) => \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(array_search($label, $labels, true) + 1);
        $this->assertSame('E5E7EB', $sheet->getStyle($col('06 Sun').$aishaRow)->getFill()->getStartColor()->getRGB());   // weekend grey
        $this->assertSame('BAE6FD', $sheet->getStyle($col('08 Tue').$aishaRow)->getFill()->getStartColor()->getRGB());   // L blue
        $this->assertSame('L', $sheet->getCell($col('08 Tue').$aishaRow)->getValue());
        $this->assertSame('DDD6FE', $sheet->getStyle($col('25 Fri').$aishaRow)->getFill()->getStartColor()->getRGB());   // H violet
        $this->assertSame('FEF3C7', $sheet->getStyle($col('Present').$aishaRow)->getFill()->getStartColor()->getRGB());     // summary amber
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, $sheet->getStyle("B{$aishaRow}")->getBorders()->getTop()->getBorderStyle());

        $legend = collect(range($head, $sheet->getHighestRow()))->first(fn ($r) => str_starts_with((string) $sheet->getCell("A{$r}")->getValue(), 'Legend:'));
        $this->assertNotNull($legend);
        // R29: the legend is merged over the whole table and wraps, so it prints in full.
        $this->assertArrayHasKey("A{$legend}:".$sheet->getHighestColumn($head).$legend, $sheet->getMergeCells());
        $this->assertTrue($sheet->getStyle("A{$legend}")->getAlignment()->getWrapText());
        // R29: the Bluedale logo is in the printed page header of every tab.
        foreach (['Monthly', 'Leave roster'] as $tab) { // the Daily tab has the logo inside the sheet (R30)
            $this->assertSame('&L&G', $sheet->getParent()->getSheetByName($tab)->getHeaderFooter()->getOddHeader(), $tab);
            $this->assertNotEmpty($sheet->getParent()->getSheetByName($tab)->getHeaderFooter()->getImages(), $tab);
        }
        $this->assertCount(1, $sheet->getParent()->getSheetByName('Daily')->getDrawingCollection());

        // CSV stays plain (no legend row added by the styling).
        $csv = $this->csv($this->viewer(), '/admin/attendance/export-month?format=csv&month=2026-12');
        $this->assertEmpty(array_filter($csv, fn ($r) => str_starts_with($r[0] ?? '', 'Legend:')));
    }

    // ---------- Task 2: summary matches ReportService ----------

    public function test_monthly_summary_matches_report_service_per_employee(): void
    {
        $aisha = $this->person('Aisha');
        $bala = $this->person('Bala', $this->ops);
        foreach (['01' => 'present', '02' => 'late', '03' => 'late', '04' => 'absent', '07' => 'on_leave', '08' => 'authorized_absence', '09' => 'missing_checkout', '10' => 'pending_review'] as $d => $s) {
            $this->day($aisha, "2026-12-$d", $s, in_array($s, ['absent', 'on_leave', 'authorized_absence'], true) ? null : '09:00:00', $s === 'present' ? '18:00:00' : null);
        }
        $this->day($bala, '2026-12-01', 'absent', null);
        $this->day($bala, '2026-12-02', 'present', '08:50:00', '17:00:00');
        $this->day($bala, '2026-11-30', 'late', '09:30:00'); // other month: not counted

        $grid = app(DashboardService::class)->month([], Carbon::parse('2026-12-01'), app(ReportService::class));
        $report = collect(app(ReportService::class)->run('monthly', ['from' => '2026-12-01', 'to' => '2026-12-31'])['rows'])->keyBy(1);

        foreach (['Aisha', 'Bala'] as $name) {
            $s = $grid['employees']->firstWhere('name', $name)['summary'];
            $r = $report[$name];
            $this->assertSame([$r[3], $r[4], $r[5], $r[6]], [$s['attended'], $s['late'], $s['absent'], $s['leave']], $name);
        }
        $this->assertSame(['attended' => 4, 'late' => 2, 'absent' => 1, 'leave' => 2], array_intersect_key($grid['employees']->firstWhere('name', 'Aisha')['summary'], array_flip(['attended', 'late', 'absent', 'leave'])));
        $this->assertSame(5, $grid['totals']['Days present (all employees)']);
        $this->assertSame(2, $grid['totals']['Employees']);
    }

    // ---------- Task 3: Status and Working hours hidden in print / export only ----------

    public function test_status_and_hours_are_on_the_page_but_not_in_print_or_exports(): void
    {
        $this->day($this->person('Aisha'), '2026-12-15', 'present', '08:55:00', '18:00:00'); // 545 min = 9h 5m
        $hr = $this->viewer();

        $this->actingAs($hr)->get('/admin/attendance')->assertOk()->assertSee('>Status</a>', false)->assertSee('9h 5m');

        $print = $this->actingAs($hr)->get('/admin/attendance/print?month=2026-12')->getContent();
        $this->assertStringNotContainsString('Status', $print);
        $this->assertStringNotContainsString('9h 5m', $print);
        $this->assertStringNotContainsString('Hours', $print);

        foreach (['/admin/attendance/export?format=csv&from=2026-12-15&to=2026-12-15', '/admin/attendance/export-month?format=csv&month=2026-12'] as $url) {
            $header = $this->headerRow($this->csv($hr, $url));
            $this->assertNotContains('Status', $header, $url);
            $this->assertNotContains('Hours', $header, $url);
            $this->assertEmpty(array_filter($header, fn ($c) => stripos($c, 'hour') !== false), $url);
        }
        $row = $this->rowFor($this->csv($hr, '/admin/attendance/export?format=csv&from=2026-12-15&to=2026-12-15'), 'Aisha');
        $this->assertNotContains('9h 5m', $row);
        $this->assertNotContains('present', $row);
    }

    // ---------- Task 4: filters ----------

    public function test_presets_compute_the_right_ranges(): void
    {
        $p = collect(DashboardService::presets(Carbon::parse('2026-12-02')))->map(fn ($r) => [$r[0]->toDateString(), $r[1]->toDateString()]);

        $this->assertSame([
            'Today' => ['2026-12-02', '2026-12-02'],
            'Yesterday' => ['2026-12-01', '2026-12-01'],
            'This week' => ['2026-11-30', '2026-12-02'],
            'Last week' => ['2026-11-23', '2026-11-29'],
            'Last 7 days' => ['2026-11-26', '2026-12-02'],
            'This month' => ['2026-12-01', '2026-12-02'],
            'Last month' => ['2026-11-01', '2026-11-30'],
        ], $p->all());

        $edge = collect(DashboardService::presets(Carbon::parse('2027-03-31')))->map(fn ($r) => [$r[0]->toDateString(), $r[1]->toDateString()]);
        $this->assertSame(['2027-02-01', '2027-02-28'], $edge['Last month']);
        $this->assertSame(['2027-03-22', '2027-03-28'], $edge['Last week']);

        $this->actingAs($this->viewer())->get('/admin/attendance')->assertOk()->assertSee('Last week')
            ->assertSee('from=2026-12-07&amp;to=2026-12-13', false);
    }

    public function test_filters_combine_and_print_and_exports_use_the_same_people_as_the_page(): void
    {
        $aisha = $this->person('Aisha');                 // Sales, late on the 14th
        $amir = $this->person('Amir');                   // Sales, present
        $anna = $this->person('Anna', $this->ops);       // Ops, late
        $this->person('Bob');                            // Sales, nothing
        $this->day($aisha, '2026-12-14', 'late', '09:40:00', null, 'present_late');
        $this->day($amir, '2026-12-14', 'present', '08:50:00');
        $this->day($anna, '2026-12-14', 'late', '09:30:00', null, 'present_late');
        $hr = $this->viewer();
        $query = 'q=A&department_id='.$this->sales->id.'&status=late';

        $page = $this->actingAs($hr)->get("/admin/attendance?$query&from=2026-12-01&to=2026-12-15&view=list")->assertOk()
            ->assertSee('Showing:')->assertSee('Department: Sales')->assertSee('Status: Late')->assertSee('Search: A');
        $this->assertSame(['Aisha'], $page->viewData('rows')->pluck('name')->unique()->values()->all());
        $page->assertSee('name="department_id" value="'.$this->sales->id.'"', false)->assertSee('name="status" value="late"', false);

        $grid = $this->actingAs($hr)->get("/admin/attendance/print?$query&month=2026-12")->assertOk()->viewData('employees');
        $this->assertSame(['Aisha'], $grid->pluck('name')->all());
        $this->assertCount(31, $grid[0]['cells']);   // all her days are shown, not only the late one

        $range = $this->csv($hr, "/admin/attendance/export?format=csv&$query&from=2026-12-01&to=2026-12-15");
        $this->assertSame(['Aisha'], collect($range)->filter(fn ($r) => in_array($r[0] ?? '', ['Aisha', 'Amir', 'Anna', 'Bob'], true))->pluck(0)->unique()->values()->all());
        $this->assertContains(['Department', 'Sales'], $range);

        $month = $this->csv($hr, "/admin/attendance/export-month?format=csv&$query&month=2026-12");
        $this->assertSame(['Aisha'], collect($month)->map(fn ($r) => preg_replace('/^.* - /', '', (string) ($r[1] ?? '')))->filter(fn ($n) => in_array($n, ['Aisha', 'Amir', 'Anna', 'Bob'], true))->values()->all()); // after "No."
    }

    public function test_rejected_status_filter_finds_rejected_scans(): void
    {
        $this->day($this->person('Dina'), '2026-12-15', 'pending_review', '08:55:00', null, 'rejected');
        $this->day($this->person('Eve'), '2026-12-15', 'pending_review', '08:55:00', null, 'pending_verification');
        $this->day($this->person('Fay'), '2026-12-15', 'present', '08:55:00');

        $rows = $this->actingAs($this->viewer())->get('/admin/attendance?status=rejected')->assertOk()->viewData('rows');
        $this->assertSame(['Dina'], $rows->pluck('name')->all());
    }

    public function test_invalid_filters_are_rejected_with_a_clear_message(): void
    {
        $hr = $this->viewer();
        $index = route('admin.attendance.index');

        $this->actingAs($hr)->get('/admin/attendance?from=2026-10-01&to=2026-12-02')->assertRedirect($index)
            ->assertSessionHasErrors(['to' => 'Pick at most 62 days. For a whole month, use Print month.']);
        $this->actingAs($hr)->get('/admin/attendance/export?format=csv&from=2026-10-01&to=2026-12-02')->assertSessionHasErrors('to');
        $this->actingAs($hr)->get('/admin/attendance?from=2026-12-10&to=2026-12-01')
            ->assertSessionHasErrors(['to' => 'The "To" date cannot be before the "From" date.']);
        foreach (['month=2026-13', 'month=abc', 'department_id=999', 'status=bogus', 'from=12/01/2026', 'q='.str_repeat('x', 101)] as $bad) {
            $this->actingAs($hr)->get("/admin/attendance/print?$bad")->assertRedirect($index);
        }
        // 62 days is fine; the redirect target itself is always valid (no loop).
        $this->actingAs($hr)->get('/admin/attendance?from=2026-10-15&to=2026-12-15')->assertOk();
        $this->actingAs($hr)->get($index)->assertOk();
    }

    public function test_access_stays_admin_only(): void
    {
        $employee = $this->person('Aisha');
        foreach (['/admin/attendance', '/admin/attendance/print', '/admin/attendance/export?format=csv', '/admin/attendance/export-month?format=csv'] as $url) {
            $this->actingAs($employee)->get($url)->assertForbidden();
        }
        auth()->logout();
        $this->get('/admin/attendance/print')->assertRedirect(route('login'));
    }

    // ---------- UI / UX review fixes ----------

    public function test_a_bad_range_keeps_the_other_filters_and_marks_the_dates(): void
    {
        $hr = $this->viewer();
        $query = 'department_id='.$this->sales->id.'&status=late&q=Ai';
        $kept = route('admin.attendance.index', ['department_id' => (string) $this->sales->id, 'status' => 'late', 'q' => 'Ai']);

        $this->actingAs($hr)->get("/admin/attendance?$query&from=2026-09-01&to=2026-12-15")->assertRedirect($kept);
        $this->actingAs($hr)->get("/admin/attendance/print?$query&month=2026-13")->assertRedirect($kept);

        // Following the redirect: message next to the dates, both date fields red, the bad dates refilled.
        $this->actingAs($hr)->followingRedirects()
            ->get("/admin/attendance?$query&from=2026-09-01&to=2026-12-15")->assertOk()
            ->assertSee('id="date-error"', false)->assertSee('Your other filters were kept.')
            ->assertSee('aria-invalid="true"', false)->assertSee('value="2026-09-01"', false)
            ->assertSee('Department: Sales')->assertSee('Status: Late');
    }

    public function test_cards_are_highlighted_only_while_the_table_shows_today(): void
    {
        $hr = $this->viewer();
        $ring = 'ring-2 ring-indigo-500';

        $this->actingAs($hr)->get('/admin/attendance?status=late')->assertSee($ring)->assertDontSee('These cards count today.');
        $this->actingAs($hr)->get('/admin/attendance?status=late&from=2026-11-02&to=2026-11-06')->assertDontSee($ring)
            ->assertSee('These cards count today. The table below shows 02 Nov – 06 Nov 2026.');
    }

    public function test_review_queue_button_is_neutral_when_nothing_is_pending(): void
    {
        $hr = $this->viewer();
        $this->actingAs($hr)->get('/admin/attendance')->assertSee('Review queue (0 pending today)')->assertDontSee('bg-amber-500 text-white');

        $this->day($this->person('Dina'), '2026-12-15', 'pending_review', '08:55:00', null, 'rejected');
        \Illuminate\Support\Facades\Cache::flush(); // the overview counts are cached for 30 s
        $this->actingAs($hr)->get('/admin/attendance')->assertSee('Review queue (1 pending today)')->assertSee('bg-amber-500 text-white');
    }

    public function test_header_groups_and_table_display(): void
    {
        $this->day($this->person('Aisha'), '2026-12-14', 'present', '08:55:00', '18:00:00');
        $html = $this->actingAs($this->viewer('Super Admin'))->get('/admin/attendance?from=2026-12-14&to=2026-12-15&view=list')->assertOk()
            ->assertSee('This table:')->assertSee('Whole month:')->assertSee('Download / Print')
            ->assertSee('<time datetime="2026-12-14">Mon 14 Dec</time>', false)   // readable date, ISO kept for machines
            ->assertSee('>Present</span>', false)->assertSee('Not checked in')       // Title-case badges
            ->assertSee('in / out')->assertSee('Check photo')
            ->getContent();
        $this->assertStringNotContainsString('bg-red-50', $html);
        $this->assertStringContainsString('data-autosubmit', $html); // choices apply at once (app.js; no inline handlers under the CSP)
        $this->assertStringNotContainsString('onchange=', $html);
    }

    public function test_several_days_show_as_a_grid_one_row_per_person(): void
    {
        $aisha = $this->person('Aisha');
        $this->person('Bob');
        $this->day($aisha, '2026-12-14', 'late', '09:40:00', '18:00:00', 'present_late');
        $this->day($aisha, '2026-12-15', 'present', '08:50:00', '17:30:00');
        $hr = $this->viewer();

        $page = $this->actingAs($hr)->get('/admin/attendance?from=2026-12-14&to=2026-12-16&department_id='.$this->sales->id)->assertOk();
        $this->assertSame('grid', $page->viewData('layout'));
        $this->assertNull($page->viewData('rows'));
        $grid = $page->viewData('grid');
        $this->assertSame(['Aisha', 'Bob'], collect($grid['employees']->items())->pluck('name')->all()); // one row each, not one per day
        $this->assertCount(3, $grid['dates']);
        $this->assertSame(['attended' => 2, 'late' => 1], array_intersect_key($grid['employees'][0]['summary'], ['attended' => 0, 'late' => 0]));

        $page->assertSee('Grid · one row per person')->assertSee('<time datetime="2026-12-14">14 Dec', false)
            ->assertSee('text-red-700 font-bold">09:40</span>', false)   // late time in red
            ->assertSee('data-late="1"', false)->assertSee('Not in')->assertSee('Hours')
            ->assertSee('title="Mon 14 Dec: Late · 9h 5m"', false)          // status and hours stay on screen
            ->assertSee('view=list', false);                                // switch to the list keeps the filters
        // Pagination by employee keeps the filters; the list layout survives Apply and paging.
        $this->assertStringContainsString('department_id='.$this->sales->id, $grid['employees']->url(2));
        $list = $this->actingAs($hr)->get('/admin/attendance?from=2026-12-14&to=2026-12-16&view=list')->assertOk()
            ->assertSee('name="view" value="list"', false);
        $this->assertStringContainsString('view=list', $list->viewData('rows')->url(2));
        // One day is always the list (it has the actions); a bad layout value is rejected.
        $this->assertSame('list', $this->actingAs($hr)->get('/admin/attendance?view=grid')->viewData('layout'));
        $this->actingAs($hr)->get('/admin/attendance?view=bogus')->assertRedirect(route('admin.attendance.index'));
    }

    public function test_month_leaves_out_admins_without_attendance_but_keeps_every_employee(): void
    {
        $this->person('Absent All Month');                                // Employee, nothing recorded: still listed
        $scanningAdmin = $this->person('Scanning Admin', null, 'HR Admin');
        $this->day($scanningAdmin, '2026-12-03', 'present', '08:50:00', '18:00:00');
        $this->person('Office Admin', null, 'Super Admin');               // never scans: left out

        $names = app(DashboardService::class)->month([], Carbon::parse('2026-12-01'), app(ReportService::class))['employees']->pluck('name');

        $this->assertContains('Absent All Month', $names);
        $this->assertContains('Scanning Admin', $names);
        $this->assertNotContains('Office Admin', $names);
        // The on-screen table still lists everyone who may scan.
        $rows = $this->actingAs($this->viewer())->get('/admin/attendance')->viewData('rows');
        $this->assertContains('Office Admin', $rows->pluck('name'));
    }

    public function test_print_page_back_link_keeps_filters_and_scrolls_on_small_screens(): void
    {
        $html = $this->actingAs($this->viewer())->get('/admin/attendance/print?month=2026-12&department_id='.$this->sales->id)->assertOk()->getContent();

        $this->assertStringContainsString('href="'.e(route('admin.attendance.index', ['department_id' => (string) $this->sales->id])).'">Back to attendance</a>', $html);
        $this->assertStringContainsString('@media screen { table.grid { min-width: 1100px; } }', $html);
    }

    public function test_page_has_print_month_form_with_month_picker_and_reset(): void
    {
        $this->actingAs($this->viewer())->get('/admin/attendance?from=2026-11-03&to=2026-11-05')->assertOk()
            ->assertSee('Print month')->assertSee('Month Excel')->assertSee('name="month" value="2026-11"', false)
            ->assertSee(route('admin.attendance.print'))->assertSee('>Reset</a>', false)->assertSee('>Apply</button>', false)
            ->assertSee('Dates: 03 Nov – 05 Nov 2026');
    }
}
