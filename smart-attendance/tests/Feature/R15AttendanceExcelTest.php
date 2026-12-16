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
        return Coordinate::stringFromColumnIndex(5 + 2 * ($day - 1)); // E = day 1 In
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
        $this->assertSame(3, (int) $s['Monthly']->getCell(Coordinate::stringFromColumnIndex(4 + 62 + 3).$r)->getValue()); // Unpaid (UL) column
        $zr = array_keys($monthly)[3];
        $this->assertSame('L', $s['Monthly']->getCell($this->dayCol(14).$zr)->getValue());

        // Daily: today's open day is "Not yet", never UL.
        $daily = $this->rows($s['Daily'], [...$names, 'Lyndon']);
        $this->assertSame('Not yet', collect($daily)->firstWhere(1, 'Bala')[5]);
        $this->assertNotContains('Lyndon', array_column($daily, 1));

        // Leave roster (same day): on leave first with type / from / to / working days, then "Not yet", names A-Z.
        $roster = array_values($this->rows($s['Leave roster'], [...$names, 'Lyndon']));
        $this->assertSame([1, 'Zul', 'L', 'On leave', 'Annual Leave', '14 Dec 2026', '15 Dec 2026', 2], array_map(fn ($v) => is_numeric($v) ? (int) $v : $v, $roster[0]));
        $this->assertSame(['azhari', 'Bala', 'saffenaz'], array_column(array_slice($roster, 1), 1));
        $this->assertSame(['Not yet', 'Not yet', 'Not yet'], array_column(array_slice($roster, 1), 2));
        $this->assertSame('Printed: 14 Dec 2026', $s['Leave roster']->getCell('A2')->getValue());
        $this->assertTrue($s['Leave roster']->getStyle('A2')->getFont()->getBold());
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
        $this->assertSame('H', array_values($this->rows($book->getSheetByName('Leave roster'), ['Bala']))[0][2]);
    }

    public function test_past_day_roster_lists_ul_in_red_and_holidays_but_not_before_counts_from(): void
    {
        $this->employee('Bala');
        $this->employee('chen');
        Holiday::create(['date' => '2026-11-30', 'name' => 'Test Holiday']);
        Setting::put('unpaid_from', '2026-12-08');
        $s = $this->book('2026-11'); // Daily / roster day = 30 Nov (a holiday)
        $this->assertSame(['H', 'H'], array_column(array_values($this->rows($s['Leave roster'], ['Bala', 'chen'])), 2));
        $this->assertStringContainsString('Public holiday: Test Holiday', array_values($this->rows($s['Leave roster'], ['Bala']))[0][3]);

        Holiday::query()->delete();
        $s = $this->book('2026-11');
        $this->assertSame([], $this->rows($s['Leave roster'], ['Bala', 'chen'])); // before "Counts from": not unpaid
        $this->assertSame('No check-in (not counted)', collect($this->rows($s['Daily'], ['Bala']))->first()[5]);

        Setting::put('unpaid_from', '2026-11-01');
        $s = $this->book('2026-11');
        $roster = $this->rows($s['Leave roster'], ['Bala', 'chen']);
        $this->assertSame(['Bala', 'chen'], array_column(array_values($roster), 1));
        $this->assertSame(['UL', 'UL'], array_column(array_values($roster), 2));
        $this->assertSame('FECACA', $s['Leave roster']->getStyle('C'.array_key_first($roster))->getFill()->getStartColor()->getRGB());
    }
}
