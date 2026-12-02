<?php

namespace Tests\Feature;

use App\Jobs\RunExport;
use App\Models\AccessLog;
use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\CorrectionRequest;
use App\Models\Export;
use App\Models\ExportLog;
use App\Models\FaceProfile;
use App\Models\FaceVerification;
use App\Models\GpsReading;
use App\Models\LivenessCheck;
use App\Models\LivenessLabTest;
use App\Models\SecurityLog;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\Logs\LogRegistry;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use LogicException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LogExportTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    private FaceVerification $photo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office hours', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Storage::fake('local');
        Carbon::setTestNow('2026-12-02 12:00:00');

        // One row in every log, including secrets that must never come out.
        $this->employee = User::factory()->create(['name' => 'Aisha'])->assignRole('Employee');
        FaceProfile::create(['user_id' => $this->employee->id, 'embedding_encrypted' => [0.123456789, 0.987654321], 'model_version' => 'm1']);
        TrustedDevice::create(['user_id' => $this->employee->id, 'device_token_hash' => hash('sha256', 'device-secret')]);
        $attempt = AttendanceAttempt::create(['user_id' => $this->employee->id, 'nonce' => 'NONCE-SUPER-SECRET-VALUE', 'type' => 'in',
            'server_time' => '2026-12-02 08:55:00', 'final_result' => 'present_on_time', 'location_result' => 'location_verified',
            'face_result' => 'face_verified', 'face_score' => 0.91]);
        $this->photo = FaceVerification::create(['attempt_id' => $attempt->id, 'selfie_path' => 'face/selfies/2026/12/secret-photo.jpg',
            'match_result' => 'face_verified', 'created_at' => now()]);
        GpsReading::create(['attempt_id' => $attempt->id, 'latitude' => 3.139, 'longitude' => 101.6869, 'accuracy_m' => 4, 'distance_m' => 2, 'created_at' => now()]);
        $day = AttendanceDay::create(['user_id' => $this->employee->id, 'work_date' => '2026-12-02', 'status' => 'open', 'day_status' => 'present', 'opened_at' => '2026-12-02 08:55:00']);
        AttendanceRecord::create(['user_id' => $this->employee->id, 'attendance_day_id' => $day->id, 'attempt_id' => $attempt->id,
            'type' => 'in', 'server_time' => '2026-12-02 08:55:00', 'status' => 'present_on_time']);
        AuditLog::create(['action' => 'employee.updated', 'old_values' => ['password' => 'old-hash', 'name' => 'A'],
            'new_values' => ['password' => 'new-hash', 'name' => 'Aisha', 'api_token' => 'tok-123'], 'created_at' => now()]);
        AccessLog::create(['resource_type' => 'attendance_photo', 'resource_id' => $this->photo->id, 'action' => 'viewed', 'created_at' => now()]);
        SecurityLog::record('login', $this->employee);
        ExportLog::create(['kind' => 'logs', 'log_types' => ['gps'], 'format' => 'csv', 'row_count' => 1, 'created_at' => now()]);
        CorrectionRequest::create(['user_id' => $this->employee->id, 'work_date' => '2026-12-01', 'requested_change' => ['check_in' => '08:50'], 'reason' => 'Forgot']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    // ---------- permission matrix: 4 roles x 8 log types ----------

    public static function matrix(): array
    {
        $allowed = [
            'Super Admin' => LogRegistry::keys(),
            'HR Admin' => ['attendance', 'verification', 'gps', 'corrections'],
            'Management' => [],
            'Employee' => [],
        ];
        $cases = [];
        foreach ($allowed as $role => $types) {
            foreach (LogRegistry::keys() as $type) {
                $cases["{$role} {$type}"] = [$role, $type, in_array($type, $types, true)];
            }
        }

        return $cases;
    }

    #[DataProvider('matrix')]
    public function test_export_permission_matrix(string $role, string $type, bool $allowed): void
    {
        Queue::fake();
        $user = $this->user($role);

        $this->actingAs($user)->get("/admin/logs/{$type}")->assertStatus($allowed ? 200 : 403);
        $this->actingAs($user)->post('/admin/logs/export', ['types' => [$type], 'format' => 'csv'])->assertStatus($allowed ? 302 : 403);

        $this->assertSame($allowed ? 1 : 0, Export::where('requested_by', $user->id)->count());
    }

    public function test_logs_index_lists_only_allowed_types(): void
    {
        $this->actingAs($this->user('HR Admin'))->get('/admin/logs')->assertOk()
            ->assertSee('GPS log')->assertSee('Correction request log')->assertDontSee('Audit log')->assertSee('Export all logs (4)');
        $this->actingAs($this->user('Super Admin'))->get('/admin/logs')->assertSee('Export all logs (8)');
        $this->actingAs($this->user('Management'))->get('/admin/logs')->assertForbidden();
    }

    // ---------- export all logs ----------

    private function workbook(Export $export): \PhpOffice\PhpSpreadsheet\Spreadsheet
    {
        return IOFactory::load(Storage::disk('local')->path($export->file_path));
    }

    private function allText(\PhpOffice\PhpSpreadsheet\Spreadsheet $book): string
    {
        $text = '';
        foreach ($book->getAllSheets() as $sheet) {
            foreach ($sheet->toArray() as $row) {
                $text .= implode('|', array_map('strval', $row))."\n";
            }
        }

        return $text;
    }

    public function test_export_all_logs_builds_one_workbook_with_a_sheet_per_allowed_log_and_is_logged(): void
    {
        $admin = $this->user('Super Admin');

        $this->actingAs($admin)->post('/admin/logs/export', ['types' => LogRegistry::keys(), 'format' => 'xlsx'])->assertRedirect('/admin/exports');

        $export = Export::firstOrFail();
        $this->assertSame('ready', $export->status); // sync queue in tests
        $book = $this->workbook($export);
        $this->assertSame(['Info', 'Attendance log', 'Verification attempt log', 'GPS log', 'Audit log', 'Access log',
            'Login and security log', 'Export log', 'Correction request log'], $book->getSheetNames());

        $log = ExportLog::where('export_id', $export->id)->firstOrFail();
        $this->assertSame($admin->id, $log->user_id);
        $this->assertSame(LogRegistry::keys(), $log->log_types);
        $this->assertSame('xlsx', $log->format);
        $this->assertGreaterThanOrEqual(8, $log->row_count);

        $this->actingAs($admin)->get('/admin/exports')->assertSee('Ready')->assertSee('Download');
    }

    public function test_hr_workbook_only_contains_hr_logs(): void
    {
        $hr = $this->user('HR Admin');

        $this->actingAs($hr)->post('/admin/logs/export', ['types' => ['attendance', 'verification', 'gps', 'corrections'], 'format' => 'xlsx']);
        $this->assertSame(['Info', 'Attendance log', 'Verification attempt log', 'GPS log', 'Correction request log'],
            $this->workbook(Export::firstOrFail())->getSheetNames());

        // Smuggling a sensitive type into the request is refused as a whole.
        $this->actingAs($hr)->post('/admin/logs/export', ['types' => ['attendance', 'audit'], 'format' => 'xlsx'])->assertForbidden();
        $this->assertSame(1, Export::count());
    }

    public function test_exports_contain_no_embedding_token_nonce_or_photo_content(): void
    {
        $admin = $this->user('Super Admin');
        $this->actingAs($admin)->post('/admin/logs/export', ['types' => LogRegistry::keys(), 'format' => 'xlsx']);
        $text = $this->allText($this->workbook(Export::firstOrFail()));

        $this->assertStringNotContainsString('0.123456789', $text);            // embedding
        $this->assertStringNotContainsString('NONCE-SUPER-SECRET-VALUE', $text); // nonce
        $this->assertStringContainsString('NONC…', $text);                     // masked nonce reference
        $this->assertStringNotContainsString('old-hash', $text);               // password in audit values
        $this->assertStringNotContainsString('tok-123', $text);                // token in audit values
        $this->assertStringContainsString('[masked]', $text);
        $this->assertStringNotContainsString('secret-photo.jpg', $text);       // photo path
        $this->assertStringNotContainsString(hash('sha256', 'device-secret'), $text);
        $this->assertStringContainsString((string) $this->photo->id, $text);   // photo reference id is there
    }

    // ---------- queue, filters, expiry ----------

    public function test_large_export_runs_through_the_queue_respects_filters_and_expires(): void
    {
        Queue::fake();
        foreach (range(1, 30) as $i) {
            GpsReading::create(['attempt_id' => AttendanceAttempt::first()->id, 'latitude' => 3.1 + $i / 1000, 'longitude' => 101.6,
                'accuracy_m' => 5, 'created_at' => '2026-11-15 09:00:00']);
        }
        $hr = $this->user('HR Admin');

        $this->actingAs($hr)->post('/admin/logs/export', ['types' => ['gps'], 'format' => 'csv', 'from' => '2026-12-01', 'to' => '2026-12-02']);
        $export = Export::firstOrFail();
        $this->assertSame('queued', $export->status);
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-02'], $export->filters);
        Queue::assertPushed(RunExport::class, fn ($job) => $job->exportId === $export->id);
        $this->actingAs($hr)->get('/admin/exports')->assertSee('Preparing');

        app()->call([new RunExport($export->id), 'handle']);
        $export->refresh();
        $this->assertSame('ready', $export->status);
        $this->assertSame(1, $export->row_count); // only the December reading, not the 30 from November
        $csv = Storage::disk('local')->get($export->file_path);
        $this->assertSame(2, count(array_filter(explode("\n", trim($csv))))); // header + 1 row

        // Download: requester only, logged.
        $this->actingAs($hr)->get("/admin/exports/{$export->id}/download")->assertOk();
        $this->assertTrue(AccessLog::where('resource_type', 'export')->where('resource_id', $export->id)->where('action', 'downloaded')->exists());
        $this->actingAs($this->user('HR Admin'))->get("/admin/exports/{$export->id}/download")->assertForbidden();

        // After 24 hours the link is dead and the file is removed by exports:prune.
        Carbon::setTestNow(now()->addHours(25));
        $this->flushSession(); // fresh sign-in: the old admin session timed out (idle limit)
        $this->actingAs($hr)->get("/admin/exports/{$export->id}/download")->assertStatus(410);
        $this->artisan('exports:prune')->assertSuccessful();
        Storage::disk('local')->assertMissing($export->file_path);
        $this->assertSame('expired', $export->fresh()->status);
    }

    public function test_pdf_and_multi_log_rules(): void
    {
        $admin = $this->user('Super Admin');
        $this->actingAs($admin)->post('/admin/logs/export', ['types' => ['gps', 'audit'], 'format' => 'csv'])->assertSessionHasErrors('format');

        config(['attendance.exports.pdf_max_rows' => 0]);
        $this->actingAs($admin)->post('/admin/logs/export', ['types' => ['gps'], 'format' => 'pdf'])->assertSessionHasErrors('format');

        config(['attendance.exports.pdf_max_rows' => 1000]);
        $this->actingAs($admin)->post('/admin/logs/export', ['types' => ['gps'], 'format' => 'pdf'])->assertSessionHasNoErrors();
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get(Export::firstOrFail()->file_path));
    }

    public function test_log_tables_are_searchable_and_filterable(): void
    {
        $admin = $this->user('Super Admin');

        $this->actingAs($admin)->get('/admin/logs/audit?q=employee.updated')->assertOk()->assertSee('employee.updated')->assertSee('[masked]')->assertDontSee('old-hash');
        $this->actingAs($admin)->get('/admin/logs/verification?status=present_on_time')->assertOk()->assertSee('Aisha');
        $this->actingAs($admin)->get('/admin/logs/verification?status=rejected_liveness')->assertOk()->assertSee('No entries');
        $this->actingAs($admin)->get('/admin/logs/gps?from=2027-01-01')->assertOk()->assertSee('No entries');
    }

    // ---------- login and security log ----------

    public function test_security_events_are_logged_without_passwords(): void
    {
        $user = User::factory()->create(['email' => 'sec@example.com'])->assignRole('Employee');

        $this->post('/login', ['email' => 'sec@example.com', 'password' => 'wrong-password-123']);
        $this->post('/login', ['email' => 'sec@example.com', 'password' => 'password']);
        $this->post('/logout');

        $events = SecurityLog::where('email', 'sec@example.com')->pluck('event')->all();
        $this->assertSame(['login_failed', 'login', 'logout'], $events);
        $this->assertStringNotContainsString('wrong-password-123', json_encode(SecurityLog::all()->toArray()));

        $admin = $this->user('Super Admin');
        $this->actingAs($admin)->put("/admin/employees/{$user->id}", ['name' => $user->name, 'email' => $user->email,
            'employee_id' => 'S1', 'status' => 'active', 'role' => 'HR Admin', 'password' => '']);
        $device = TrustedDevice::create(['user_id' => $user->id, 'device_token_hash' => str_repeat('d', 64)]);
        $this->actingAs($admin)->post("/admin/employees/{$user->id}/devices/{$device->id}/revoke", ['reason' => 'Lost phone']);

        $this->assertTrue(SecurityLog::where('event', 'role_changed')->where('user_id', $user->id)->exists());
        $this->assertSame('HR Admin', SecurityLog::where('event', 'role_changed')->first()->details['to']);
        $this->assertTrue(SecurityLog::where('event', 'device_revoked')->where('user_id', $user->id)->exists());
    }

    // ---------- append-only ----------

    public function test_log_tables_cannot_be_updated_or_deleted(): void
    {
        $models = [
            AuditLog::first(), AccessLog::first(), SecurityLog::first(), ExportLog::first(), GpsReading::first(), $this->photo,
            LivenessCheck::create(['attempt_id' => AttendanceAttempt::first()->id, 'result' => 'liveness_passed', 'created_at' => now()]),
            LivenessLabTest::create(['sample_type' => 'live_face', 'created_at' => now()]),
        ];

        foreach ($models as $model) {
            foreach (['update', 'delete'] as $op) {
                try {
                    $op === 'update' ? $model->update(['created_at' => now()->subYear()]) : $model->delete();
                    $this->fail(class_basename($model)." allowed {$op}");
                } catch (LogicException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_no_route_can_change_or_delete_a_log(): void
    {
        $logWords = '/log|audit|access|security|export|gps|verification|liveness|face-photos/i';
        $offenders = collect(Route::getRoutes())->filter(function ($route) use ($logWords) {
            $uri = $route->uri();
            $changes = array_intersect($route->methods(), ['PUT', 'PATCH', 'DELETE'])
                || (in_array('POST', $route->methods(), true) && preg_match('/update|delete|destroy|edit|remove/i', $uri));

            return $changes && preg_match($logWords, $uri);
        })->map(fn ($r) => implode('|', $r->methods()).' '.$r->uri())->values()->all();

        $this->assertSame([], $offenders, 'Routes that could change logs: '.implode(', ', $offenders));
    }
}
