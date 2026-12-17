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
use App\Services\ReportService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/** Streamed / chunked report exports. Fake employees only. */
class ReportExportTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Storage::fake('local');
        Carbon::setTestNow('2026-12-04 20:00:00');
        $this->hr = User::factory()->create()->assignRole('HR Admin');

        $dept = Department::create(['name' => 'Ops']);
        $a = User::factory()->create(['name' => 'Test Alpha', 'employee_id' => 'T-001', 'department_id' => $dept->id])->assignRole('Employee');
        $b = User::factory()->create(['name' => 'Test Beta', 'employee_id' => 'T-002'])->assignRole('Employee');
        $this->day($a, '2026-11-30', 'present', '08:55', '17:55');
        $this->day($a, '2026-12-01', 'late', '09:30', '18:00');
        $this->day($a, '2026-12-02', 'absent');
        $this->day($b, '2026-11-30', 'on_leave');
        $this->day($b, '2026-12-01', 'present', '08:40', '17:10');
        $this->day($b, '2026-12-01', 'absent'); // duplicate row of a date: the first one counts
        AttendanceAttempt::create(['user_id' => $a->id, 'nonce' => 'n', 'type' => 'in', 'server_time' => '2026-12-02 08:40:00',
            'final_result' => 'rejected_face_mismatch', 'face_result' => 'rejected_face_mismatch', 'face_score' => 0.31, 'distance_m' => 12]);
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
    }

    private function csv(string $content): array
    {
        return array_map(fn ($l) => str_getcsv($l, ',', '"', ''), array_filter(explode("\n", trim($content)), fn ($l) => $l !== ''));
    }

    private const F = ['from' => '2026-11-30', 'to' => '2026-12-04'];

    public static function types(): array
    {
        return array_map(fn ($t) => [$t], array_combine(array_keys(ReportService::TYPES), array_keys(ReportService::TYPES)));
    }

    /** @dataProvider types */
    public function test_streamed_report_matches_the_in_memory_report(string $type): void
    {
        $reports = app(ReportService::class);
        $run = $reports->run($type, self::F, true);
        $stream = $reports->stream($type, self::F, true);

        $this->assertSame($run['rows']->all(), iterator_to_array($stream['rows'], false));
        $this->assertSame($run['totals'], ($stream['totals'])());
        $this->assertSame($run['columns'], $stream['columns']);
        $this->assertSame($run['rows']->count(), $reports->countRows($type, self::F, true, 1000));
    }

    public function test_csv_downloads_are_streamed_with_the_report_layout(): void
    {
        $response = $this->actingAs($this->hr)->get('/admin/reports/export?type=daily&from=2026-11-30&to=2026-12-04&format=csv');

        $response->assertOk();
        $this->assertInstanceOf(StreamedResponse::class, $response->baseResponse);
        $lines = $this->csv($response->streamedContent());
        $this->assertStringEndsWith('Daily attendance', $lines[0][0]);
        $this->assertContains(['Date', 'Employee', 'Employee ID', 'Department', 'Check-in', 'Check-out', 'Hours', 'Status'], $lines);
        $this->assertContains(['2026-12-01', 'Test Beta', 'T-002', '', '08:40', '', '8:30', 'present'], $lines);
        $this->assertContains(['Total: Days', '5'], $lines);
        $this->assertSame(5, ExportLog::where('format', 'csv')->firstOrFail()->row_count);
    }

    public function test_days_are_read_in_chunks_not_all_at_once(): void
    {
        $user = User::factory()->create(['name' => 'Test Bulk'])->assignRole('Employee');
        $rows = [];
        foreach (range(0, 1199) as $i) {
            $rows[] = ['user_id' => $user->id, 'work_date' => Carbon::parse('2020-01-01')->addDays($i)->toDateString(),
                'opened_at' => null, 'status' => 'no_scan', 'day_status' => 'absent', 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 300) as $chunk) {
            DB::table('attendance_days')->insert($chunk);
        }

        DB::enableQueryLog();
        $count = 0;
        foreach (app(ReportService::class)->stream('daily', ['from' => '2020-01-01', 'to' => '2023-12-31', 'user_id' => $user->id])['rows'] as $row) {
            $count++;
        }
        $dayQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => str_contains($q, 'from "attendance_days"'));

        $this->assertSame(1200, $count);
        $this->assertCount(3, $dayQueries, '1200 rows in pages of 500');
        $this->assertTrue($dayQueries->every(fn ($q) => str_contains($q, 'limit 500')));
    }

    public function test_counting_stops_past_the_limit(): void
    {
        $this->assertSame(3, app(ReportService::class)->countRows('daily', self::F, false, 2));
    }

    public function test_large_csv_is_queued_then_written_as_a_stream(): void
    {
        config(['attendance.exports.sync_max_rows' => 1]);
        Queue::fake();

        $this->actingAs($this->hr)->get('/admin/reports/export?type=absences&from=2026-11-30&to=2026-12-04&format=csv')
            ->assertRedirect('/admin/exports');
        $export = Export::firstOrFail();
        app()->call([new RunExport($export->id), 'handle']);
        $export->refresh();

        $this->assertSame('ready', $export->status);
        $this->assertSame(2, $export->row_count);
        $lines = $this->csv(Storage::disk('local')->get($export->file_path));
        $this->assertContains(['2026-11-30', 'Test Beta', '', 'Leave', ''], $lines);
        $this->assertContains(['Total: Unpaid (no check-in / check-out)', '1'], $lines);
    }

    public function test_exports_contain_no_biometric_data_or_photo_paths(): void
    {
        foreach (array_keys(ReportService::TYPES) as $type) {
            $stream = app(ReportService::class)->stream($type, self::F, true);
            $out = fopen('php://memory', 'w+');
            app(\App\Services\ExportService::class)->writeCsv($stream, $out);
            rewind($out);
            $content = stream_get_contents($out);

            foreach (['embedding', 'selfie', 'photo', 'face/', 'registration_photo', 'phash'] as $forbidden) {
                $this->assertStringNotContainsStringIgnoringCase($forbidden, $content, "{$type} export contains {$forbidden}");
            }
        }
    }

    public function test_viewers_without_detail_permission_get_no_scores(): void
    {
        $management = User::factory()->create()->assignRole('Management');
        $content = $this->actingAs($management)
            ->get('/admin/reports/export?type=verification_failures&from=2026-11-30&to=2026-12-04&format=csv')
            ->assertOk()->streamedContent();

        $this->assertStringContainsString('rejected_face_mismatch', $content);
        $this->assertStringNotContainsString('Face score', $content);
        $this->assertStringNotContainsString('0.31', $content);
    }

    public function test_spreadsheet_formulas_in_names_are_neutralised(): void
    {
        $evil = User::factory()->create(['name' => '=HYPERLINK("http://x","y")'])->assignRole('Employee');
        $this->day($evil, '2026-12-03', 'absent');

        $content = $this->actingAs($this->hr)->get('/admin/reports/export?type=absences&from=2026-12-03&to=2026-12-03&format=csv')
            ->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $content);
        $this->assertStringNotContainsString(',=HYPERLINK', $content);
    }

    public function test_export_is_logged_without_personal_data_and_is_admin_only(): void
    {
        $alpha = User::where('name', 'Test Alpha')->first();
        $this->actingAs($this->hr)->get("/admin/reports/export?type=daily&from=2026-11-30&to=2026-12-04&user_id={$alpha->id}&format=csv")->assertOk();

        $log = ExportLog::firstOrFail();
        $this->assertSame($this->hr->id, $log->user_id);
        $this->assertEquals(['from' => '2026-11-30', 'to' => '2026-12-04', 'user_id' => $alpha->id], $log->filters);
        $this->assertStringNotContainsString('Test Alpha', json_encode($log->toArray()));

        $employee = User::where('name', 'Test Beta')->first();
        $this->actingAs($employee)->get('/admin/reports/export?type=daily&format=csv')->assertForbidden();
    }
}
