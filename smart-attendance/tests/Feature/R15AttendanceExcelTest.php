<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

/**
 * R15 month Excel: tabs Monthly, Daily, Leave roster; UL only for a working day that is over and from the "Counts
 * from" date, "Not yet" for today; names sorted ignoring case and numbered after sorting. "Today" is Mon 2026-12-14 09:15.
 */
class R15AttendanceExcelTest extends TestCase
{
    use RefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-14 09:15:00');
        Storage::fake('local');
        $this->super = User::factory()->create(['name' => 'Annie', 'email' => 'annie@bluedale.com.my', 'created_at' => '2025-01-01'])->assignRole('Super Admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(string $name, array $attrs = []): User
    {
        return User::factory()->create($attrs + ['name' => $name, 'created_at' => '2025-01-01'])->assignRole('Employee');
    }

    private function checkIn(User $u, string $date): void
    {
        $day = AttendanceDay::create(['user_id' => $u->id, 'work_date' => $date, 'opened_at' => "$date 08:55:00", 'status' => 'open', 'day_status' => 'present']);
        $rec = AttendanceRecord::create(['user_id' => $u->id, 'attendance_day_id' => $day->id, 'type' => 'in', 'server_time' => "$date 08:55:00", 'status' => 'present_on_time']);
        $day->update(['check_in_record_id' => $rec->id]);
    }

    /** @return array<string, Worksheet> */
    private function book(string $month): array
    {
        $response = $this->actingAs($this->super)->get("/admin/attendance/export-month?format=xlsx&month=$month")->assertOk();
        $this->assertStringContainsString('BGOC-attendance-', (string) $response->headers->get('content-disposition')); // same file name pattern
        $book = IOFactory::load($response->baseResponse->getFile()->getPathname());
        $this->assertSame(['Daily', 'Monthly', 'Leave roster'], $book->getSheetNames());

        return ['Monthly' => $book->getSheetByName('Monthly'), 'Daily' => $book->getSheetByName('Daily'), 'Leave roster' => $book->getSheetByName('Leave roster')];
    }

    /** [row number => [A, B, ...]] of the rows whose column B is one of $names, in sheet order. */
    private function rows(Worksheet $sheet, array $names): array
    {
        $out = [];
        foreach ($sheet->toArray(null, false, false, false) as $i => $row) {
            if (in_array($row[1] ?? null, $names, true)) {
                $out[$i + 1] = $row;
            }
        }

        return $out;
    }

    private function dayCol(int $day): string
    {
        return Coordinate::stringFromColumnIndex(4 + 2 * ($day - 1)); // D = day 1 In (after No., Employee ID - Name, Department)
    }

    public function test_three_tabs_ul_rules_not_yet_roster_and_case_insensitive_names(): void
    {
        Setting::put('unpaid_from', '2026-12-08'); // Leave board > Rules "Counts from"
        $names = ['Zul', 'saffenaz', 'Bala', 'azhari'];
        foreach ($names as $n) {
            $this->employee($n);
        }
        $this->employee('Lyndon', ['email' => 'lyndon@bluedale.com.my']); // owners stay out of the Excel
        $bala = User::where('name', 'Bala')->sole();
        $zul = User::where('name', 'Zul')->sole();
        $this->checkIn($bala, '2026-12-07');
        Leave::create(['user_id' => $zul->id, 'type' => 'annual', 'start_date' => '2026-12-14', 'end_date' => '2026-12-15', 'status' => 'approved', 'days' => 2]);
        Holiday::create(['date' => '2026-12-10', 'name' => 'Test Holiday']);

        $s = $this->book('2026-12');

        // Monthly: case-insensitive A-Z, numbered 1..4 after sorting, Lyndon not there.
        $monthly = $this->rows($s['Monthly'], [...$names, 'Lyndon']);
        $this->assertSame(['azhari', 'Bala', 'saffenaz', 'Zul'], array_column(array_values($monthly), 1));
        $this->assertSame([1, 2, 3, 4], array_map('intval', array_column(array_values($monthly), 0)));
        $r = array_search('Bala', array_column($monthly, 1, null), true);
        $r = array_keys($monthly)[$r];
        $cell = fn (int $day) => $s['Monthly']->getCell($this->dayCol($day).$r)->getValue();
        $this->assertSame(['08:55', null, 'UL', 'UL', 'H', 'UL', 'Not yet'], [$cell(7), $cell(4), $cell(8), $cell(9), $cell(10), $cell(11), $cell(14)]);
        $this->assertNull($cell(13)); // Sunday
        $this->assertSame('FECACA', $s['Monthly']->getStyle($this->dayCol(8).$r)->getFill()->getStartColor()->getRGB());
        $this->assertNotSame('FECACA', $s['Monthly']->getStyle($this->dayCol(4).$r)->getFill()->getStartColor()->getRGB()); // before "Counts from"
        $this->assertSame(3, (int) $s['Monthly']->getCell(Coordinate::stringFromColumnIndex(3 + 62 + 3).$r)->getValue()); // Unpaid (UL) column
        $zr = array_keys($monthly)[3];
        $this->assertSame('L', $s['Monthly']->getCell($this->dayCol(14).$zr)->getValue());

        // Daily: today's open day is "Not yet", never UL.
        $daily = $this->rows($s['Daily'], [...$names, 'Lyndon']);
        $this->assertSame('Not yet', collect($daily)->firstWhere(1, 'Bala')[5]);
        $this->assertNotContains('Lyndon', array_column($daily, 1));

        // Leave roster: the whole-year LEAVE SUMMARY, every employee (owners out), leave dates under the month.
        $ws = $s['Leave roster'];
        $this->assertSame('LEAVE SUMMARY - 2026', $ws->getCell('A1')->getValue());
        $this->assertSame(['NAME', 'JAN', 'DEC'], [$ws->getCell('B4')->getValue(), $ws->getCell('C4')->getValue(), $ws->getCell('N4')->getValue()]);
        $col = array_map(fn ($r) => (string) $ws->getCell('B'.$r)->getValue(), range(5, $ws->getHighestRow()));
        foreach ($names as $n) {
            $this->assertNotEmpty(array_filter($col, fn ($v) => str_starts_with($v, $n."\n")), "$n missing");
        }
        $this->assertEmpty(array_filter($col, fn ($v) => str_starts_with($v, 'Lyndon')));
        $zr = 5 + array_key_first(array_filter($col, fn ($v) => str_starts_with($v, "Zul\n")));
        $this->assertStringContainsString('14 & 15 - AL', (string) $ws->getCell('N'.$zr)->getValue());
    }

    public function test_this_table_excel_is_the_same_three_tabs_for_the_day_shown(): void
    {
        $this->employee('Bala');
        Holiday::create(['date' => '2026-12-10', 'name' => 'Test Holiday']);
        $response = $this->actingAs($this->super)->get('/admin/attendance/export?format=xlsx&from=2026-12-10&to=2026-12-10')->assertOk();
        $this->assertStringContainsString('BGOC-attendance-December-2026', (string) $response->headers->get('content-disposition'));
        $book = IOFactory::load($response->baseResponse->getFile()->getPathname());
        $this->assertSame(['Daily', 'Monthly', 'Leave roster'], $book->getSheetNames());
        $this->assertStringContainsString('Thu 10 Dec 2026', (string) $book->getSheetByName('Daily')->getCell('A1')->getValue());
        $this->assertSame('LEAVE SUMMARY - 2026', $book->getSheetByName('Leave roster')->getCell('A1')->getValue());
    }

    public function test_management_role_sees_whole_year_leave_summary_read_only(): void
    {
        $hod = User::factory()->create(['name' => 'Hod']);
        $hod->assignRole('Management');
        $this->actingAs($hod)->get(route('admin.leave-board.year', ['year' => 2026]))->assertOk()->assertSee('LEAVE SUMMARY - 2026');
        $this->actingAs($hod)->get(route('admin.leave-board.export', ['year' => 2026]))->assertOk();
        $this->actingAs($hod)->get(route('admin.leave-board.year', ['year' => 2026, 'print' => 1]))->assertOk()->assertSee('data-print', false);
        foreach (['admin.leave-board.index', 'admin.leave-board.rules', 'admin.leaves.index', 'admin.employees.index', 'admin.settings.edit', 'admin.holidays.index', 'admin.schedules.index', 'admin.payroll.index', 'admin.logs.index', 'admin.privacy.index'] as $name) {
            $this->actingAs($hod)->get(route($name))->assertForbidden();
        }
        foreach (['admin.leave-board.save', 'admin.leave-board.carry'] as $name) {
            $this->actingAs($hod)->post(route($name))->assertForbidden();
        }
        $this->assertSame([], User::role('Management')->whereKeyNot($hod->id)->pluck('name')->all()); // nobody else gets it by default
        $this->actingAs(User::factory()->create()->assignRole('Employee'))->get(route('admin.leave-board.year', ['year' => 2026]))->assertForbidden();
    }
}
