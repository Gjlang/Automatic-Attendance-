<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\Leave;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Notifications\LeaveUpdate;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** R11: leave with proof + approval emails, dashboard arrival order. "Today" is Wednesday 2026-12-09. */
class LeaveProofAndArrivalOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $annie;

    private User $hr;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        // HR's one-step decision in the app; the two-step email flow is tested in R15MailApprovalsTest.
        Setting::put('leave_hod_emails', '');
        Setting::put('leave_management_emails', '');
        WorkSchedule::create(['name' => 'Office', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-09 15:00:00');
        Storage::fake('local');
        Notification::fake();
        Setting::put('leave_requests_enabled', true);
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
        $u->forceFill(['created_at' => '2026-11-01 08:00:00'])->save();

        return $u;
    }

    private function pdf(string $name = 'mc.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << >>\n%%EOF\n");
    }

    /** A real 1x1 PNG, as the signature pad sends it. */
    public const SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private function ask(User $u, array $data = [])
    {
        return $this->actingAs($u)->post('/my-leave', $data + [
            'type' => 'sick', 'start_date' => '2026-12-10', 'end_date' => '2026-12-11', 'note' => 'Fever',
            'company' => 'Bluedale Integrated (M) Sdn. Bhd.', 'signature' => self::SIGNATURE,
            'proofs' => [UploadedFile::fake()->image('mc.jpg'), $this->pdf()],
        ]);
    }

    private function checkIn(User $u, string $time, string $date = '2026-12-09', string $status = 'present'): void
    {
        $day = AttendanceDay::create(['user_id' => $u->id, 'work_date' => $date, 'opened_at' => "$date $time", 'status' => 'open',
            'day_status' => $status, 'expected_end_at' => "$date 18:00:00"]);
        $rec = AttendanceRecord::create(['user_id' => $u->id, 'attendance_day_id' => $day->id, 'type' => 'in',
            'server_time' => "$date $time", 'status' => 'present_on_time']);
        $day->update(['check_in_record_id' => $rec->id]);
    }

    public function test_employee_submits_with_proof_files_stored_privately_and_hr_is_emailed(): void
    {
        $bala = $this->person('Bala');
        $this->ask($bala)->assertRedirect('/my-leave')->assertSessionHasNoErrors();

        $leave = Leave::sole();
        $this->assertSame('pending', $leave->status);
        $this->assertCount(2, $leave->attachments);
        $this->assertSame(['image/jpeg', 'application/pdf'], array_column($leave->attachments, 'mime'));
        foreach ($leave->attachments as $f) {
            $this->assertStringStartsWith("leave-proofs/{$leave->id}/", $f['path']);
            Storage::disk('local')->assertExists($f['path']);   // private disk (storage/app/private), not public
        }

        Notification::assertSentTo([$this->annie, $this->hr], LeaveUpdate::class, fn ($n) => $n->kind === 'submitted');
        Notification::assertNotSentTo($bala, LeaveUpdate::class);
        // Sick leave: no emergency addresses.
        Notification::assertSentTimes(LeaveUpdate::class, 2);

        // The email renders, links to the review page and does not attach the proof.
        $mail = (new LeaveUpdate('submitted', $leave))->toMail($this->hr);
        $this->assertEmpty($mail->attachments);
        $html = (string) $mail->render();
        $this->assertStringContainsString('Bala', $html);
        $this->assertStringContainsString('Fever', $html);
        $this->assertStringContainsString('/leaves/'.Leave::sole()->id.'/form', $html); // straight to the form HR signs
    }

    public function test_emergency_leave_also_emails_chang_and_lyndon(): void
    {
        $this->ask($this->person('Bala'), ['type' => 'emergency'])->assertSessionHasNoErrors();

        $sentTo = [];
        Notification::assertSentOnDemand(LeaveUpdate::class, function ($n, $channels, AnonymousNotifiable $to) use (&$sentTo) {
            $sentTo[] = $to->routeNotificationFor('mail');

            return true;
        });
        sort($sentTo);
        $this->assertSame(['chang@bluedale.com.my', 'lyndon@bluedale.com.my'], $sentTo);
    }

    public function test_wrong_type_too_big_too_many_and_missing_proof_are_refused(): void
    {
        $bala = $this->person('Bala');
        // A real upload (not UploadedFile::fake(), which reports a type from the name): PHP text named .jpg.
        $tmp = tempnam(sys_get_temp_dir(), 'lp');
        file_put_contents($tmp, "<?php echo 'not an image';");
        $fakeJpg = new UploadedFile($tmp, 'photo.jpg', null, null, true);
        $this->ask($bala, ['proofs' => [$fakeJpg]])->assertSessionHasErrors('proofs.0');
        $this->ask($bala, ['proofs' => [UploadedFile::fake()->create('big.pdf', 5121, 'application/pdf')]])->assertSessionHasErrors('proofs.0');
        $png = tempnam(sys_get_temp_dir(), 'lp');
        imagepng(imagecreatetruecolor(4, 4), $png);
        $this->ask($bala, ['proofs' => [$this->pdf('a.pdf'), $this->pdf('b.pdf'), $this->pdf('c.pdf'), $this->pdf('d.pdf')]])->assertSessionHasErrors('proofs');
        $this->ask($bala, ['type' => 'emergency', 'proofs' => []])->assertSessionHasErrors('proofs'); // sick may follow later
        $this->ask($bala, ['note' => ''])->assertSessionHasErrors('note');
        $this->assertSame(0, Leave::count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        // The name does not decide the type: a PNG named .pdf is a PNG (allowed), stored and served as image/png.
        $this->ask($bala, ['proofs' => [new UploadedFile($png, 'renamed.pdf', null, null, true)]])->assertSessionHasNoErrors();
        $f = Leave::sole()->attachments[0];
        $this->assertSame('image/png', $f['mime']);
        $this->assertStringEndsWith('.png', $f['path']);
    }

    public function test_sick_leave_is_sent_without_mc_and_the_mc_is_added_later_for_hr_to_see(): void
    {
        $bala = $this->person('Bala');
        $other = $this->person('Other');
        $this->ask($bala, ['proofs' => []])->assertSessionHasNoErrors();
        $leave = Leave::sole();
        $this->assertTrue($leave->missingProof());
        $this->actingAs($this->hr)->get('/admin/leaves')->assertSee('No document yet');
        $this->actingAs($this->hr)->get("/leaves/{$leave->id}/form")->assertSee('No document yet', false);

        // HR approves before the MC: allowed, and the approval email asks for the MC.
        $this->actingAs($this->hr)->post("/admin/leaves/{$leave->id}/approve", ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        Notification::assertSentTo($bala, LeaveUpdate::class, fn ($n) => $n->kind === 'decided'
            && str_contains((string) $n->toMail($bala)->render(), 'Please add your document'));

        // Only the owner adds; nobody else can, even to see whether the leave exists.
        $this->actingAs($other)->post("/my-leave/{$leave->id}/proofs", ['proofs' => [$this->pdf()]])->assertNotFound();
        $this->actingAs($bala)->post("/my-leave/{$leave->id}/proofs", ['proofs' => [$this->pdf('mc.pdf')]])
            ->assertRedirect('/my-leave')->assertSessionHasNoErrors();
        $leave->refresh();
        $this->assertFalse($leave->missingProof());
        $this->assertSame(['mc.pdf'], array_column($leave->attachments, 'name'));
        Storage::disk('local')->assertExists($leave->attachments[0]['path']);
        $this->assertTrue(AuditLog::where('action', 'leave.proof_added')->exists());
        // HR and Super Admin are emailed that the MC arrived (not the employee).
        Notification::assertSentTo([$this->annie, $this->hr], LeaveUpdate::class, fn ($n) => $n->kind === 'proof_added'
            && $n->shouldSend($this->hr, 'mail') && str_contains((string) $n->toMail($this->hr)->render(), 'added a document'));
        Notification::assertNotSentTo($bala, LeaveUpdate::class, fn ($n) => $n->kind === 'proof_added');

        // HR and Super Admin open it; another employee cannot.
        $this->actingAs($this->hr)->get("/leave-proofs/{$leave->id}/0")->assertOk();
        $this->actingAs($this->annie)->get("/leave-proofs/{$leave->id}/0")->assertOk();
        $this->actingAs($other)->get("/leave-proofs/{$leave->id}/0")->assertForbidden();
        $this->actingAs($this->hr)->get('/admin/leaves')->assertDontSee('No document yet')->assertSee('mc.pdf');

        // At most 3 files in all; a refused upload leaves no file behind.
        $this->actingAs($bala)->post("/my-leave/{$leave->id}/proofs", ['proofs' => [$this->pdf('a.pdf'), $this->pdf('b.pdf'), $this->pdf('c.pdf')]])
            ->assertSessionHasErrors('proofs');
        $this->assertCount(1, Storage::disk('local')->allFiles("leave-proofs/{$leave->id}"));

        // Cancelled leave takes no more documents.
        $this->actingAs($this->hr)->post("/admin/leaves/{$leave->id}/cancel", ['reason' => 'Back early'])->assertSessionHasNoErrors();
        $this->actingAs($bala)->post("/my-leave/{$leave->id}/proofs", ['proofs' => [$this->pdf()]])->assertSessionHasErrors('proofs');
        $this->assertCount(1, Leave::sole()->attachments);
    }

    public function test_a_holiday_added_moved_or_removed_later_is_never_counted_as_annual_leave(): void
    {
        $bala = $this->person('Bala');
        $bala->update(['annual_leave_days' => 12]);
        // Fri 18 Dec - Fri 25 Dec: the weekend is skipped -> 6 working days.
        $leave = app(\App\Services\LeaveService::class)->create(['user_id' => $bala->id, 'type' => 'annual',
            'start_date' => '2026-12-18', 'end_date' => '2026-12-25', 'status' => 'approved'], $this->hr);
        $this->assertSame(6, $leave->days);
        $balance = fn () => app(\App\Services\LeaveService::class)->balance($bala->fresh(), 2026);
        $this->assertSame(['taken' => 6, 'balance' => 6], array_intersect_key($balance(), ['taken' => 0, 'balance' => 0]));

        $xmas = \App\Models\Holiday::create(['name' => 'Christmas', 'date' => '2026-12-25']);
        $this->assertSame(5, $leave->fresh()->days);
        $this->assertSame(7, $balance()['balance']);

        $xmas->update(['date' => '2027-01-01']); // moved out of the leave
        $this->assertSame(6, $leave->fresh()->days);

        $xmas->update(['date' => '2026-12-24']); // moved back in
        $this->assertSame(5, $leave->fresh()->days);
        $xmas->delete();
        $this->assertSame(6, $leave->fresh()->days);
    }

    public function test_proof_is_only_reachable_by_owner_hr_and_super_admin(): void
    {
        $bala = $this->person('Bala');
        $this->ask($bala);
        $url = '/leave-proofs/'.Leave::sole()->id.'/0';

        auth()->logout();
        $this->get($url)->assertRedirect('/login');
        $this->actingAs($this->person('Other'))->get($url)->assertForbidden();
        $this->actingAs($this->person('Manager', 'Management'))->get($url)->assertForbidden();
        $this->actingAs($bala)->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->hr)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($this->annie)->get('/leave-proofs/'.Leave::sole()->id.'/1')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->annie)->get('/leave-proofs/'.Leave::sole()->id.'/7')->assertNotFound();
    }

    public function test_hr_approves_super_admin_rejects_once_and_nobody_decides_their_own(): void
    {
        $bala = $this->person('Bala');
        $chen = $this->person('Chen');
        $this->ask($bala);
        $this->ask($chen, ['start_date' => '2026-12-14', 'end_date' => '2026-12-14']);
        [$one, $two] = Leave::orderBy('id')->get();

        // HR approves (no reason needed); a second decision is refused.
        // A signed form needs the approver's signature too.
        $this->actingAs($this->hr)->post("/admin/leaves/{$one->id}/approve")->assertSessionHasErrors('signature');
        $this->actingAs($this->hr)->post("/admin/leaves/{$one->id}/approve", ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $this->assertNotNull($one->fresh()->approver_signature);
        $one->refresh();
        $this->assertSame(['approved', $this->hr->id], [$one->status, (int) $one->approved_by]);
        $this->assertNotNull($one->decided_at);
        $this->actingAs($this->annie)->post("/admin/leaves/{$one->id}/reject", ['reason' => 'Late', 'signature' => self::SIGNATURE])->assertSessionHasErrors('reason');
        $this->assertSame('approved', $one->fresh()->status);

        // Super Admin rejects: a reason is required and goes to the employee.
        $this->actingAs($this->annie)->post("/admin/leaves/{$two->id}/reject")->assertSessionHasErrors('reason');
        $this->actingAs($this->annie)->post("/admin/leaves/{$two->id}/reject", ['reason' => 'Busy week', 'signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $this->assertSame(['rejected', 'Busy week'], [$two->fresh()->status, $two->fresh()->decision_reason]);

        $audit = AuditLog::where('action', 'leave.rejected')->sole();
        $this->assertSame([$this->annie->id, 'Busy week'], [$audit->actor_id, $audit->reason]);
        $this->assertSame($this->hr->id, AuditLog::where('action', 'leave.approved')->sole()->actor_id);

        Notification::assertSentTo($bala, LeaveUpdate::class, fn ($n) => $n->kind === 'decided');
        Notification::assertSentTo($chen, LeaveUpdate::class, fn ($n) => $n->kind === 'decided');
        $html = (string) (new LeaveUpdate('decided', $two->fresh()))->toMail($chen)->render();
        $this->assertStringContainsString('rejected', $html);
        $this->assertStringContainsString('Busy week', $html);

        // HR asks for their own leave: they cannot approve it (Super Admin can).
        $this->ask($this->hr, ['start_date' => '2026-12-21', 'end_date' => '2026-12-21']);
        $own = Leave::where('user_id', $this->hr->id)->sole();
        $this->actingAs($this->hr)->post("/admin/leaves/{$own->id}/approve")->assertSessionHasErrors('reason');
        $this->assertSame('pending', $own->fresh()->status);
        $this->actingAs($this->annie)->post("/admin/leaves/{$own->id}/approve", ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();

        // Employees cannot decide at all.
        $this->ask($bala, ['start_date' => '2026-12-28', 'end_date' => '2026-12-28']);
        $this->actingAs($chen)->post('/admin/leaves/'.Leave::latest('id')->first()->id.'/approve')->assertForbidden();
    }

    public function test_admin_list_filters_and_pending_badge(): void
    {
        $bala = $this->person('Bala');
        $this->ask($bala);
        $this->ask($this->person('Chen'), ['start_date' => '2027-01-05', 'end_date' => '2027-01-05']);

        $this->actingAs($this->hr)->get('/admin/leaves')->assertOk()->assertSee('2 pending')->assertSee('mc.jpg');
        $this->actingAs($this->hr)->get('/admin/leaves?month=2027-01')->assertSee('05 Jan 2027')->assertDontSee('10 Dec 2026');
        $this->actingAs($this->hr)->get("/admin/leaves?user_id={$bala->id}")->assertSee('10 Dec 2026')->assertDontSee('05 Jan 2027');
        $this->actingAs($this->hr)->get('/admin/leaves?status=approved')->assertSee('No leave records.');
        $this->actingAs($bala)->get('/my-leave')->assertOk()->assertSee('Pending')->assertSee('mc.jpg');
    }

    public function test_approved_leave_is_on_leave_in_dashboard_and_excel_and_blocks_archive_while_pending(): void
    {
        $bala = $this->person('Bala');
        $this->ask($bala, ['start_date' => '2026-12-09', 'end_date' => '2026-12-09']);
        $leave = Leave::sole();

        // Pending leave blocks archiving.
        $this->actingAs($this->annie)->post("/admin/employees/{$bala->id}/archive")->assertSessionHasErrors('archive');
        $this->assertNull($bala->fresh()->archived_at);

        $this->actingAs($this->hr)->post("/admin/leaves/{$leave->id}/approve", ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();
        $row = collect($this->actingAs($this->hr)->get('/admin/attendance')->viewData('rows')->items())->firstWhere('name', 'Bala');
        $this->assertSame('on_leave', $row['status']);

        $response = $this->actingAs($this->hr)->get('/admin/attendance/export-month?format=xlsx&month=2026-12')->assertOk();
        $daily = IOFactory::load($response->baseResponse->getFile()->getPathname())->getSheetByName('Daily');
        $r = collect(range(1, $daily->getHighestRow()))->first(fn ($i) => $daily->getCell("B$i")->getValue() === 'E-Bala - Bala'); // Employee ID - Name
        $this->assertSame('On leave', $daily->getCell("F$r")->getValue());
        $this->assertNotSame('FECACA', $daily->getStyle("F$r")->getFill()->getStartColor()->getRGB());
    }

    public function test_dashboard_today_is_numbered_in_arrival_order_with_the_rest_below(): void
    {
        $names = fn () => collect($this->actingAs($this->hr)->get('/admin/attendance')->viewData('rows')->items());

        // Nobody checked in yet: everyone in the lower block, numbered, divider shown first.
        $this->person('Zed');
        $this->person('Amy');
        $page = $this->actingAs($this->hr)->get('/admin/attendance')->assertOk();
        $this->assertSame(['Amy', 'Zed'], $names()->pluck('name')->intersect(['Amy', 'Zed'])->values()->all());
        $page->assertSee('Not yet checked in / On leave / Absent');

        // Arrivals: earliest first, a same-minute tie by seconds, then name; late ones in their place.
        $this->checkIn(User::where('name', 'Zed')->sole(), '08:40:30');
        $this->checkIn(User::where('name', 'Amy')->sole(), '09:25:00', status: 'late');
        $tie = $this->person('Tia');
        $this->checkIn($tie, '08:40:10');
        $this->checkIn($this->annie, '08:05:00');           // Annie and the others still show on the web
        $rows = $names();
        $this->assertSame(['Annie', 'Tia', 'Zed', 'Amy'], $rows->take(4)->pluck('name')->all());
        $this->assertTrue($rows->skip(4)->every(fn ($r) => $r['check_in'] === null));

        $html = $this->actingAs($this->hr)->get('/admin/attendance')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-testid="not-in-divider"'));
        preg_match_all('/data-testid="row-no">(\d+)</', $html, $m);
        $this->assertSame(range(1, $rows->count()), array_map('intval', $m[1]));
        $this->assertLessThan(strpos($html, 'not-in-divider'), strpos($html, 'Amy'));

        // A chosen sort still wins; ranges keep the old default (name).
        $this->assertSame('Amy', collect($this->actingAs($this->hr)->get('/admin/attendance?sort=name')->viewData('rows')->items())->first()['name']);
    }
}
