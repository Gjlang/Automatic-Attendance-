<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\FaceVerification;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\AttendanceService;
use App\Services\DashboardService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Fixtures\DemoAttendanceSeeder;
use Tests\TestCase;

/** 2026-12-02 is a Wednesday. Default schedule 09:00-18:00 Mon-Fri. */
class DashboardTest extends TestCase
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
        Storage::fake(config('attendance.face.disk'));
        Carbon::setTestNow('2026-12-02 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $name, ?Department $dept = null, string $role = 'Employee'): User
    {
        return User::factory()->create(['name' => $name, 'department_id' => ($dept ?? $this->sales)->id, 'employee_id' => 'E-'.$name.'-'.Str::random(4)])->assignRole($role);
    }

    /** A day with a check-in (and optional check-out) and their attempts, like the scan flow produces. */
    private function day(User $user, string $dayStatus, array $o = []): AttendanceDay
    {
        $date = $o['date'] ?? '2026-12-02';
        $day = AttendanceDay::create([
            'user_id' => $user->id, 'work_date' => $date, 'opened_at' => "$date ".($o['in'] ?? '08:55:00'),
            'status' => $o['status'] ?? 'open', 'day_status' => $dayStatus, 'expected_end_at' => "$date 18:00:00",
        ]);
        $attempt = AttendanceAttempt::create([
            'user_id' => $user->id, 'nonce' => 'n', 'type' => 'in', 'server_time' => "$date ".($o['in'] ?? '08:55:00'),
            'final_result' => $o['in_status'] ?? 'present_on_time',
            'location_result' => $o['location'] ?? 'location_verified', 'distance_m' => 2.5, 'accuracy_m' => 4,
            'face_result' => $o['face'] ?? 'face_verified', 'face_score' => $o['face_score'] ?? 0.91,
            'liveness_result' => $o['liveness'] ?? 'liveness_passed', 'liveness_score' => 0.88,
        ]);
        $attempt->gpsReadings()->create(['latitude' => 3.1390123, 'longitude' => 101.6869456, 'accuracy_m' => 4, 'distance_m' => 2.5, 'created_at' => now()]);
        $in = AttendanceRecord::create([
            'user_id' => $user->id, 'attendance_day_id' => $day->id, 'attempt_id' => $attempt->id, 'type' => 'in',
            'server_time' => "$date ".($o['in'] ?? '08:55:00'), 'status' => $o['in_status'] ?? 'present_on_time',
            'needs_review' => $o['needs_review'] ?? false, 'review_reason' => $o['reason'] ?? null,
        ]);
        $day->update(['check_in_record_id' => $in->id]);

        if (! empty($o['out'])) {
            $outAttempt = AttendanceAttempt::create(['user_id' => $user->id, 'nonce' => 'n', 'type' => 'out',
                'server_time' => "$date {$o['out']}", 'final_result' => 'checked_out', 'location_result' => 'location_verified',
                'face_result' => 'face_verified', 'liveness_result' => 'liveness_passed']);
            $out = AttendanceRecord::create(['user_id' => $user->id, 'attendance_day_id' => $day->id, 'attempt_id' => $outAttempt->id,
                'type' => 'out', 'server_time' => "$date {$o['out']}", 'status' => 'checked_out']);
            $day->update(['check_out_record_id' => $out->id, 'closed_at' => "$date {$o['out']}", 'status' => 'closed', 'total_minutes' => 545]);
        }

        return $day;
    }

    /** One employee in every status for today. */
    private function seedToday(): array
    {
        $p = [];
        $this->day($p['present'] = $this->person('Aisha'), 'present');
        $this->day($p['late'] = $this->person('Bala', $this->ops), 'late', ['in' => '09:40:00', 'in_status' => 'present_late']);
        $this->day($p['out'] = $this->person('Chen'), 'present', ['out' => '18:00:00']);
        $this->day($p['pending'] = $this->person('Dina'), 'pending_review', ['status' => 'unverified', 'in_status' => 'rejected',
            'face' => 'rejected_face_mismatch', 'face_score' => 0.12, 'needs_review' => true, 'reason' => 'Face does not match']);
        $p['leave'] = $this->person('Ehsan');
        Leave::create(['user_id' => $p['leave']->id, 'type' => 'annual', 'start_date' => '2026-12-01', 'end_date' => '2026-12-03', 'status' => 'approved']);
        $p['holiday'] = $this->person('Farah', $this->ops);
        Holiday::create(['date' => '2026-12-02', 'name' => 'Ops day', 'department_id' => $this->ops->id]);
        $p['missing'] = $this->person('Gopal');
        $this->day($p['absent'] = $this->person('Hana'), 'absent', ['status' => 'no_scan']);
        $this->person('Inactive')->update(['status' => 'inactive']);

        return $p;
    }

    private function viewer(string $role = 'HR Admin'): User
    {
        return $this->person('Zz '.$role, null, $role); // also an employee (use-attendance): not checked in today
    }

    // ---------- overview ----------

    public function test_overview_counts_match_seeded_data_including_leave_holiday_and_pending(): void
    {
        $this->seedToday();
        $hr = $this->viewer();

        $this->actingAs($hr)->getJson('/admin/attendance/overview')->assertOk()->assertJson([
            'total' => 9,            // 8 active employees + the HR viewer, inactive excluded
            'present' => 3,          // on time, late, checked out
            'late' => 1,
            'absent' => 1,
            'not_checked_in' => 2,   // Gopal + the viewer
            'checked_out' => 1,
            'pending' => 1,
            'on_leave' => 1,
            'holiday' => 1,
            'attendance_pct' => 42.9, // 3 / (9 - leave - holiday)
        ]);
    }

    public function test_overview_is_cached_for_30_seconds(): void
    {
        $hr = $this->viewer();
        $this->actingAs($hr)->getJson('/admin/attendance/overview')->assertJson(['present' => 0]);

        $this->day($this->person('New'), 'present');
        $this->actingAs($hr)->getJson('/admin/attendance/overview')->assertJson(['present' => 0]);

        Carbon::setTestNow(now()->addSeconds(31));
        $this->actingAs($hr)->getJson('/admin/attendance/overview')->assertJson(['present' => 1]);
    }

    public function test_dashboard_page_shows_cards_table_and_charts(): void
    {
        $this->seedToday();

        $this->actingAs($this->viewer())->get('/admin/attendance')
            ->assertOk()
            ->assertSee('Pending verification')
            ->assertSee('Aisha')->assertSee('Hana')
            ->assertSee('Attendance rate, last 30 days')
            ->assertSee('Late arrivals by department')
            ->assertSee('Show as table');
    }

    // ---------- filters ----------

    private function names(string $query, ?User $viewer = null): array
    {
        $response = $this->actingAs($viewer ?? $this->viewer())->get('/admin/attendance?'.$query)->assertOk();

        return collect($response->viewData('rows')->items())->pluck('name')->all();
    }

    public function test_each_filter_works(): void
    {
        $p = $this->seedToday();
        $hr = $this->viewer();

        $this->assertSame(['Bala'], $this->names('status=late', $hr));
        $this->assertEqualsCanonicalizing(['Aisha', 'Bala', 'Chen'], $this->names('status=present', $hr)); // one day: arrival order (own test)
        $this->assertSame(['Chen'], $this->names('status=checked_out', $hr));
        $this->assertSame(['Dina'], $this->names('status=pending', $hr));
        $this->assertSame(['Ehsan'], $this->names('status=on_leave', $hr));
        $this->assertSame(['Farah'], $this->names('status=holiday', $hr));
        $this->assertSame(['Hana'], $this->names('status=absent', $hr));
        $this->assertSame(['Gopal', 'Zz HR Admin'], $this->names('status=not_checked_in', $hr));
        $this->assertSame(['Bala', 'Farah'], $this->names('department_id='.$this->ops->id, $hr));
        $this->assertSame(['Chen'], $this->names('q=E-Chen', $hr));
        $this->assertSame(['Dina'], $this->names('needs_review=1', $hr));
        $this->assertSame(['Dina'], $this->names('verification=face_failed', $hr));
        $this->assertSame([], $this->names('verification=location_failed', $hr));
        $this->assertSame('Zz HR Admin', $this->names('sort=name&dir=desc', $hr)[0]);
    }

    public function test_date_range_shows_one_row_per_employee_per_day(): void
    {
        $user = $this->person('Aisha');
        $this->day($user, 'late', ['date' => '2026-12-01', 'in' => '09:30:00', 'in_status' => 'present_late']);
        $this->day($user, 'present');

        $response = $this->actingAs($this->viewer())->get('/admin/attendance?from=2026-12-01&to=2026-12-02&q=Aisha&view=list')->assertOk();
        $rows = collect($response->viewData('rows')->items());

        $this->assertSame(['2026-12-01' => 'late', '2026-12-02' => 'present'], $rows->sortBy('date')->pluck('status', 'date')->all());
    }

    public function test_pagination_keeps_filters(): void
    {
        foreach (range(1, 27) as $i) {
            $this->person("Missing {$i}");
        }

        $hr = $this->viewer(); // in Sales too, so 28 not checked in
        $rows = $this->actingAs($hr)->get('/admin/attendance?status=not_checked_in&department_id='.$this->sales->id)->viewData('rows');

        $this->assertSame(28, $rows->total());
        $this->assertStringContainsString('status=not_checked_in', $rows->nextPageUrl());
        $this->assertStringContainsString('department_id='.$this->sales->id, $rows->nextPageUrl());
        $this->assertCount(3, $this->actingAs($hr)->get($rows->nextPageUrl())->viewData('rows')->items());
    }

    // ---------- roles ----------

    public function test_dashboard_access_by_role(): void
    {
        $this->actingAs($this->viewer('Employee'))->get('/admin/attendance')->assertForbidden();
        $this->actingAs($this->viewer('Employee'))->getJson('/admin/attendance/overview')->assertForbidden();
        $this->actingAs($this->viewer('Management'))->get('/admin/attendance')->assertOk();
        $this->actingAs($this->viewer('Super Admin'))->get('/admin/attendance')->assertOk();
    }

    public function test_management_sees_summaries_but_no_gps_photos_or_scores(): void
    {
        $p = $this->seedToday();
        $manager = $this->viewer('Management');

        $this->actingAs($manager)->get('/admin/attendance')
            ->assertOk()->assertSee('Dina')->assertDontSee('Liveness')->assertDontSee('Any verification');
        $this->actingAs($manager)->get('/admin/attendance?verification=face_failed')->assertSessionHasNoErrors();

        $this->actingAs($manager)->get("/admin/employees/{$p['pending']->id}/attendance")
            ->assertOk()
            ->assertSee('summary')
            ->assertDontSee('Verification history')
            ->assertDontSee('3.139012')   // coordinates
            ->assertDontSee('(0.12)');    // face score as rendered for HR

        $this->actingAs($manager)->get('/admin/review')->assertForbidden();

        // HR does see the evidence.
        $this->actingAs($this->viewer())->get("/admin/employees/{$p['pending']->id}/attendance")
            ->assertSee('Verification history')->assertSee('3.139012')->assertSee('(0.12)');
    }

    // ---------- access logs ----------

    public function test_profile_and_photo_views_create_access_logs(): void
    {
        $user = $this->person('Aisha');
        $day = $this->day($user, 'present');
        $attempt = AttendanceAttempt::find($day->checkIn->attempt_id);
        Storage::disk(config('attendance.face.disk'))->put('face/selfies/x.jpg', 'jpeg');
        $check = FaceVerification::create(['attempt_id' => $attempt->id, 'selfie_path' => 'face/selfies/x.jpg', 'match_result' => 'face_verified', 'created_at' => now()]);

        // Management has no photo permission: no link.
        $this->actingAs($this->viewer('Management'))->get("/admin/employees/{$user->id}/attendance")->assertOk()->assertDontSee('/admin/face-photos/');

        $super = $this->viewer('Super Admin');
        $response = $this->actingAs($super)->get("/admin/employees/{$user->id}/attendance")->assertOk();
        $this->assertSame(2, AccessLog::where('resource_type', 'employee_profile')->where('resource_id', $user->id)->count());

        $url = $response->viewData('photoUrls')[$check->id];
        $this->actingAs($super)->get($url)->assertOk();
        $this->assertTrue(AccessLog::where('resource_type', 'attendance_photo')->where('resource_id', $check->id)->where('actor_id', $super->id)->exists());
    }

    // ---------- performance ----------

    public function test_table_query_count_does_not_grow_with_employees(): void
    {
        $count = function (int $employees): int {
            foreach (range(1, $employees) as $i) {
                $this->day($this->person('P'.uniqid()), 'present', ['out' => '18:00:00']);
            }
            $hr = $this->viewer();
            app(DashboardService::class)->overview(); // warm the cache so only the table is measured
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($hr)->get('/admin/attendance')->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $small = $count(3);
        Cache::flush();
        $large = $count(20);

        $this->assertSame($small, $large, "Query count grew from {$small} to {$large}: N+1 on the dashboard table.");
    }

    // ---------- review queue ----------

    private function reviewer(): User
    {
        return $this->viewer();
    }

    public function test_review_queue_lists_waiting_records_with_aging(): void
    {
        $p = $this->seedToday();
        Carbon::setTestNow('2026-12-03 12:00:00');

        $this->actingAs($this->reviewer())->get('/admin/review')
            ->assertOk()->assertSee('Dina')->assertSee('Face does not match')->assertSee('waiting 1 day')->assertDontSee('Aisha');
        $this->assertTrue(AccessLog::where('resource_type', 'review_queue')->exists());
    }

    public function test_approving_a_rejected_check_in_makes_it_valid_and_keeps_the_original(): void
    {
        $p = $this->seedToday();
        $record = AttendanceRecord::where('user_id', $p['pending']->id)->firstOrFail();
        $hr = $this->reviewer();

        $this->actingAs($hr)->post("/admin/review/{$record->id}/approve")->assertSessionHasErrors('comment');
        $this->actingAs($hr)->post("/admin/review/{$record->id}/approve", ['comment' => 'Checked CCTV, it was her'])->assertRedirect();

        $record->refresh();
        $this->assertSame('present_on_time', $record->status);
        $this->assertSame('rejected', $record->original_status);
        $this->assertFalse($record->needs_review);
        $this->assertSame('approved', $record->review_decision);
        $this->assertSame($hr->id, $record->reviewed_by);
        $day = $record->day->fresh();
        $this->assertSame('open', $day->status);
        $this->assertSame('present', $day->day_status);

        $log = AuditLog::where('action', 'attendance.review_approved')->firstOrFail();
        $this->assertSame('rejected', $log->old_values['status']);
        $this->assertSame('present_on_time', $log->new_values['status']);
        $this->assertSame('Checked CCTV, it was her', $log->reason);

        // Cannot be decided twice, and it left the queue.
        $this->actingAs($hr)->post("/admin/review/{$record->id}/reject", ['comment' => 'again'])->assertSessionHasErrors('comment');
        $this->actingAs($hr)->get('/admin/review')->assertDontSee('Face does not match');
    }

    public function test_rejecting_a_check_in_marks_the_day_absent(): void
    {
        $p = $this->seedToday();
        $record = AttendanceRecord::where('user_id', $p['pending']->id)->firstOrFail();

        $this->actingAs($this->reviewer())->post("/admin/review/{$record->id}/reject", ['comment' => 'Not in the office (CCTV)']);

        $this->assertSame('rejected', $record->fresh()->status);
        $this->assertSame('rejected', $record->fresh()->review_decision);
        $this->assertSame('absent', $record->day->fresh()->day_status);
        $this->assertTrue(AuditLog::where('action', 'attendance.review_rejected')->exists());
    }

    public function test_approving_a_rejected_check_out_closes_the_day_at_its_own_time(): void
    {
        $user = $this->person('Aisha');
        $day = $this->day($user, 'present');
        $attempt = AttendanceAttempt::create(['user_id' => $user->id, 'nonce' => 'n', 'type' => 'out', 'server_time' => '2026-12-02 18:02:00',
            'final_result' => 'rejected_outside_radius', 'location_result' => 'rejected_outside_radius']);
        $out = AttendanceRecord::create(['user_id' => $user->id, 'attendance_day_id' => $day->id, 'attempt_id' => $attempt->id, 'type' => 'out',
            'server_time' => '2026-12-02 18:02:00', 'status' => 'rejected', 'needs_review' => true, 'review_reason' => 'Outside office radius']);
        Carbon::setTestNow('2026-12-02 20:00:00');

        $this->actingAs($this->reviewer())->post("/admin/review/{$out->id}/approve", ['comment' => 'Was at the loading bay']);

        $day->refresh();
        $this->assertSame('closed', $day->status);
        $this->assertSame($out->id, $day->check_out_record_id);
        $this->assertSame('2026-12-02 18:02:00', $day->closed_at->toDateTimeString());
        $this->assertSame(547, $day->total_minutes); // 08:55 -> 18:02
        $this->assertSame('checked_out', $out->fresh()->status);
    }

    public function test_request_retake_shows_a_notice_to_the_employee(): void
    {
        $p = $this->seedToday();
        $record = AttendanceRecord::where('user_id', $p['pending']->id)->firstOrFail();
        $this->actingAs($this->reviewer())->post("/admin/review/{$record->id}/retake", ['comment' => 'Selfie too dark, scan again']);

        $this->assertSame('retake', $record->fresh()->review_decision);
        $this->assertSame('rejected', $record->fresh()->status); // unchanged
        $this->assertSame(AttendanceService::class, get_class(app(AttendanceService::class)));
        $this->assertSame($record->id, app(AttendanceService::class)->pendingRetake($p['pending'])?->id);
        $this->assertTrue(AuditLog::where('action', 'attendance.review_retake')->exists());
    }

    public function test_review_needs_review_attendance_permission(): void
    {
        $p = $this->seedToday();
        $record = AttendanceRecord::where('user_id', $p['pending']->id)->firstOrFail();

        $this->actingAs($this->viewer('Employee'))->get('/admin/review')->assertForbidden();
        $this->actingAs($this->viewer('Management'))->post("/admin/review/{$record->id}/approve", ['comment' => 'ok'])->assertForbidden();
        $this->assertSame('rejected', $record->fresh()->status);
    }

    public function test_demo_data_in_every_status_renders_on_every_page_for_every_role(): void
    {
        $this->seed(DemoAttendanceSeeder::class);
        $employees = User::role('Employee')->get();
        $statuses = ['present', 'late', 'absent', 'not_checked_in', 'checked_out', 'pending', 'on_leave', 'holiday', 'missing_checkout', 'off'];

        foreach (['Super Admin' => [200, 200], 'HR Admin' => [200, 200], 'Management' => [200, 403], 'Employee' => [403, 403]] as $role => [$dash, $review]) {
            $viewer = $this->viewer($role);
            $this->actingAs($viewer)->get('/admin/attendance')->assertStatus($dash);
            $this->actingAs($viewer)->get('/admin/review')->assertStatus($review);
            if ($dash === 200) {
                foreach ($statuses as $status) {
                    $this->actingAs($viewer)->get('/admin/attendance?status='.$status)->assertOk();
                }
                $this->actingAs($viewer)->get('/admin/attendance?from='.today()->subDays(20)->toDateString().'&to='.today()->toDateString())->assertOk();
                foreach ($employees as $employee) {
                    foreach (['daily', 'weekly', 'monthly'] as $tab) {
                        $this->actingAs($viewer)->get("/admin/employees/{$employee->id}/attendance?tab={$tab}")->assertOk();
                    }
                }
            }
        }

        $overview = app(DashboardService::class)->overview();
        foreach (['present', 'late', 'checked_out', 'pending', 'on_leave', 'holiday', 'not_checked_in'] as $key) {
            $this->assertGreaterThan(0, $overview[$key], "Demo data should cover {$key}");
        }
    }

    public function test_late_arrivals_are_shown_as_red_rows(): void
    {
        $this->seedToday();

        $html = $this->actingAs($this->viewer())->get('/admin/attendance')->assertOk()->getContent();

        preg_match_all('/<tr class="([^"]*)"\s+data-late="1"\s*>.*?<\/tr>/s', $html, $late);
        $this->assertCount(1, $late[0]);                                // only Bala checked in after 09:10
        $this->assertStringContainsString('Bala', $late[0][0]);
        $this->assertStringContainsString('border-red-500', $late[1][0]); // red bar (and the Late badge), no red background
        $this->assertStringContainsString('data-live="1"', $html);      // today's table refreshes itself

        $this->actingAs($this->viewer())->get('/admin/attendance?from=2026-11-01&to=2026-11-02')
            ->assertSee('data-live="0"', false);
    }

    public function test_bulk_review_decides_every_selected_record_with_one_comment(): void
    {
        $p = $this->seedToday();
        $a = AttendanceRecord::where('user_id', $p['pending']->id)->firstOrFail();
        $b = AttendanceRecord::where('user_id', $this->day($this->person('Kim'), 'pending_review', ['status' => 'unverified',
            'in_status' => 'rejected', 'needs_review' => true, 'reason' => 'Outside office radius'])->user_id)->firstOrFail();
        $untouched = AttendanceRecord::where('user_id', $this->day($this->person('Lee'), 'pending_review', ['status' => 'unverified',
            'in_status' => 'rejected', 'needs_review' => true, 'reason' => 'x'])->user_id)->firstOrFail();
        $hr = $this->reviewer();

        $this->actingAs($hr)->get('/admin/review')->assertSee('Select all on this page')->assertSee('Approve selected');

        // A comment is optional to approve, required to reject or ask for a retake.
        $this->actingAs($hr)->post('/admin/review/bulk', ['ids' => [$a->id, $b->id], 'decision' => 'reject'])->assertSessionHasErrors('comment');
        $this->actingAs($hr)->post('/admin/review/bulk', ['ids' => [$a->id, $b->id], 'decision' => 'retake'])->assertSessionHasErrors('comment');
        $this->actingAs($hr)->post('/admin/review/bulk', ['decision' => 'approve', 'comment' => 'ok ok'])->assertSessionHasErrors('ids');

        $this->actingAs($hr)->post('/admin/review/bulk', ['ids' => [$a->id, $b->id], 'decision' => 'approve', 'comment' => 'CCTV checked for both'])
            ->assertSessionHas('status', '2 record(s) updated.');

        foreach ([$a, $b] as $r) {
            $this->assertSame('present_on_time', $r->fresh()->status);
            $this->assertSame('approved', $r->fresh()->review_decision);
        }
        $this->assertSame('rejected', $untouched->fresh()->status);
        $this->assertSame(2, AuditLog::where('action', 'attendance.review_approved')->where('reason', 'CCTV checked for both')->count());

        // Already reviewed ones are skipped, not decided twice.
        $this->actingAs($hr)->post('/admin/review/bulk', ['ids' => [$a->id, $untouched->id], 'decision' => 'reject', 'comment' => 'second pass'])
            ->assertSessionHas('status', '1 record(s) updated. 1 skipped (already reviewed, or your own scan).');
        $this->assertSame('present_on_time', $a->fresh()->status);
        $this->assertSame('rejected', $untouched->fresh()->review_decision);

        $this->actingAs($this->viewer('Management'))->post('/admin/review/bulk', ['ids' => [$b->id], 'decision' => 'reject', 'comment' => 'nope'])
            ->assertForbidden();
    }

    public function test_profile_tabs_and_late_trend(): void
    {
        $user = $this->person('Aisha');
        $this->day($user, 'late', ['date' => '2026-11-25', 'in' => '09:30:00', 'in_status' => 'present_late']);
        $this->day($user, 'present', ['out' => '18:00:00']);
        $hr = $this->viewer();

        $this->actingAs($hr)->get("/admin/employees/{$user->id}/attendance")->assertOk()->assertSee('Wed 02 Dec');
        $this->actingAs($hr)->get("/admin/employees/{$user->id}/attendance?tab=weekly")->assertOk()->assertSee('2026-11-23');
        $response = $this->actingAs($hr)->get("/admin/employees/{$user->id}/attendance?tab=monthly")->assertOk()->assertSee('2026-11');
        $this->assertSame(1, $response->viewData('lateTrend')->sum('value'));
        $this->actingAs($this->viewer('Employee'))->get("/admin/employees/{$user->id}/attendance")->assertForbidden();
    }

    // ---------- easy date filter, review button, HR status change ----------

    public function test_quick_date_buttons_and_day_arrows(): void
    {
        $this->seedToday();

        $this->actingAs($this->viewer())->get('/admin/attendance')->assertOk()
            ->assertSee('Yesterday')->assertSee('Last 7 days')->assertSee('Wed 02 Dec 2026')
            ->assertSee('from=2026-12-01&amp;to=2026-12-01', false)  // yesterday / previous day
            ->assertSee('from=2026-11-26&amp;to=2026-12-02', false); // last 7 days
    }

    public function test_review_button_opens_photos_with_approve_for_that_day(): void
    {
        $p = $this->seedToday();
        $day = AttendanceDay::where('user_id', $p['pending']->id)->firstOrFail();
        $record = AttendanceRecord::where('user_id', $p['pending']->id)->firstOrFail();
        $hr = $this->viewer('Super Admin');

        $this->actingAs($hr)->get('/admin/attendance')->assertSee('Review: in or not?')->assertSee(route('admin.days.photos', $day));
        $this->actingAs($hr)->get(route('admin.days.photos', $day))->assertOk()
            ->assertSee('Approve, they were in')->assertSee(route('admin.review.decide', [$record, 'approve']));

        $this->actingAs($hr)->from(route('admin.days.photos', $day))
            ->post(route('admin.review.decide', [$record, 'approve']), ['comment' => 'Seen on CCTV'])->assertRedirect(route('admin.days.photos', $day));
        $this->assertSame('present', $day->fresh()->day_status);
        $this->actingAs($hr)->get(route('admin.days.photos', $day))->assertDontSee('Approve, they were in');
    }

    public function test_super_admin_and_hr_can_change_any_status_with_a_reason(): void
    {
        $p = $this->seedToday();
        $present = AttendanceDay::where('user_id', $p['present']->id)->firstOrFail();

        foreach (['Super Admin', 'HR Admin'] as $role) {
            $this->actingAs($this->viewer($role))->get('/admin/attendance')->assertSee('Change status');
        }
        $hr = $this->viewer('HR Admin');

        $this->actingAs($hr)->post('/admin/attendance/status', ['user_id' => $p['present']->id, 'work_date' => '2026-12-02', 'status' => 'late'])
            ->assertSessionHasErrors('reason');
        $this->actingAs($hr)->post('/admin/attendance/status', ['user_id' => $p['present']->id, 'work_date' => '2026-12-02', 'status' => 'pending_review', 'reason' => 'x x'])
            ->assertSessionHasErrors('status');

        $this->actingAs($hr)->post('/admin/attendance/status', ['user_id' => $p['present']->id, 'work_date' => '2026-12-02', 'status' => 'late', 'reason' => 'Came 09:30, scanner was down'])
            ->assertSessionHasNoErrors();
        $this->assertSame('late', $present->fresh()->day_status);
        $log = AuditLog::where('action', 'attendance.status_changed')->firstOrFail();
        $this->assertSame('present', $log->old_values['day_status']);
        $this->assertSame('Came 09:30, scanner was down', $log->reason);

        // Never scanned: the day is created with the new status, and the cards update at once.
        $this->actingAs($hr)->post('/admin/attendance/status', ['user_id' => $p['missing']->id, 'work_date' => '2026-12-02', 'status' => 'present', 'reason' => 'Worked on site'])
            ->assertSessionHasNoErrors();
        $this->assertSame('present', AttendanceDay::where('user_id', $p['missing']->id)->value('day_status'));
        $this->actingAs($hr)->get('/admin/attendance?status=not_checked_in')->assertDontSee('Gopal');
    }

    public function test_management_cannot_change_status(): void
    {
        $p = $this->seedToday();
        $boss = $this->viewer('Management');

        $this->actingAs($boss)->get('/admin/attendance')->assertOk()->assertDontSee('Change status');
        $this->actingAs($boss)->post('/admin/attendance/status', ['user_id' => $p['present']->id, 'work_date' => '2026-12-02', 'status' => 'absent', 'reason' => 'nope'])
            ->assertForbidden();
    }
    public function test_review_queue_filters_by_employee_department_and_date_and_bulk_approve_needs_no_comment(): void
    {
        $dina = $this->day($this->person('Dina'), 'pending_review', ['status' => 'unverified', 'in_status' => 'rejected', 'needs_review' => true, 'reason' => 'x']);
        $this->day($this->person('Omar', $this->ops), 'pending_review', ['status' => 'unverified', 'in_status' => 'rejected', 'needs_review' => true, 'reason' => 'x']);
        $hr = $this->reviewer();

        $this->actingAs($hr)->get('/admin/review?q=Dina')->assertOk()->assertSee('Dina')->assertDontSee('Omar');
        $this->actingAs($hr)->get('/admin/review?department_id='.$this->ops->id)->assertOk()->assertSee('Omar')->assertDontSee('Dina');
        $this->actingAs($hr)->get('/admin/review?date=2026-12-01')->assertOk()->assertDontSee('Omar')->assertSee('Nothing waiting for review.');
        $this->actingAs($hr)->get('/admin/review?date=not-a-date')->assertSessionHasErrors('date');

        $record = AttendanceRecord::where('user_id', $dina->user_id)->firstOrFail();
        $this->actingAs($hr)->post('/admin/review/bulk', ['ids' => [$record->id], 'decision' => 'approve'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', '1 record(s) updated.');
        $this->assertSame(1, AuditLog::where('action', 'attendance.review_approved')->where('reason', 'Approved in bulk')->count());
    }
}
