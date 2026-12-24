<?php

namespace Tests\Feature;

use App\Models\Holiday;
use App\Models\Leave;
use App\Models\Setting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\LeaveService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The paper leave form online: company, key holder, days, signatures, balance, printable form. "Today" is Wed 2026-12-09. */
class LeaveFormTest extends TestCase
{
    use RefreshDatabase;

    private const SIGNATURE = LeaveAndShiftsTest::SIGNATURE;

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
        $this->hr = User::factory()->create(['name' => 'Hr Person'])->assignRole('HR Admin');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(string $name = 'Bala', array $attrs = []): User
    {
        return User::factory()->create(['name' => $name, 'position' => 'Designer'] + $attrs)->assignRole('Employee');
    }

    private function ask(User $u, array $data = [])
    {
        return $this->actingAs($u)->post('/my-leave', $data + [
            'type' => 'annual', 'start_date' => '2026-12-14', 'end_date' => '2026-12-18', 'note' => 'Holiday',
            'company' => 'Bluedale Media (M) Sdn. Bhd.', 'signature' => self::SIGNATURE,
        ]);
    }

    public function test_request_counts_working_days_without_weekends_or_holidays_and_keeps_form_fields(): void
    {
        Holiday::create(['date' => '2026-12-16', 'name' => 'Company day']);
        $bala = $this->employee();
        $chen = $this->employee('Chang');

        // Annual leave needs no document; the key holder is a colleague.
        $this->ask($bala, ['key_holder_id' => $chen->id])->assertSessionHasNoErrors()->assertRedirect('/my-leave');
        $leave = Leave::sole();
        $this->assertSame(4, $leave->days); // Mon-Fri minus the Wednesday holiday
        $this->assertSame('Bluedale Media (M) Sdn. Bhd.', $leave->company);
        $this->assertSame($chen->id, $leave->key_holder_id);
        Storage::disk('local')->assertExists($leave->applicant_signature);
        $this->assertNull($leave->attachments);

        // A weekend only has no working days.
        $this->ask($this->employee('Dina'), ['start_date' => '2026-12-12', 'end_date' => '2026-12-13'])->assertSessionHasErrors('start_date');
    }

    public function test_company_signature_key_holder_and_document_rules(): void
    {
        $bala = $this->employee();
        $this->ask($bala, ['company' => 'Some Other Sdn Bhd'])->assertSessionHasErrors('company');
        $this->ask($bala, ['signature' => ''])->assertSessionHasErrors('signature');
        $this->ask($bala, ['signature' => 'https://example.test/x.png'])->assertSessionHasErrors('signature');
        $this->ask($bala, ['signature' => 'data:image/png;base64,'.base64_encode('not a png')])->assertSessionHasErrors('signature');
        $this->ask($bala, ['key_holder_id' => $bala->id])->assertSessionHasErrors('key_holder_id');
        $this->ask($bala, ['key_holder_id' => $this->employee('Not A Holder')->id])->assertSessionHasErrors('key_holder_id');
        // Medical / emergency types need the "(attached document)".
        $this->ask($bala, ['type' => 'medical_unpaid'])->assertSessionHasErrors('proofs');
        $this->ask($bala, ['type' => 'emergency_unpaid', 'proofs' => [UploadedFile::fake()->image('letter.jpg')]])->assertSessionHasNoErrors();
        $this->assertSame(0, Leave::where('type', '!=', 'emergency_unpaid')->count());
    }

    public function test_balance_counts_approved_annual_and_medical_days_this_year(): void
    {
        $bala = $this->employee('Bala', ['annual_leave_days' => 14]);
        $service = app(LeaveService::class);
        foreach ([['annual', '2026-03-02', '2026-03-03', 'approved'], ['emergency', '2026-04-06', '2026-04-06', 'approved'],
                  ['annual', '2026-05-04', '2026-05-08', 'rejected'], ['sick', '2026-06-01', '2026-06-02', 'approved'],
                  ['medical_unpaid', '2026-07-01', '2026-07-01', 'approved'], ['annual', '2025-12-01', '2025-12-05', 'approved']] as [$type, $from, $to, $status]) {
            $service->create(['user_id' => $bala->id, 'type' => $type, 'start_date' => $from, 'end_date' => $to, 'status' => $status], $this->hr);
        }

        $this->assertSame(['year' => 2026, 'eligible' => true, 'entitlement' => 14, 'carried' => 0, 'taken' => 3, 'balance' => 11, 'medical' => 3], $service->balance($bala));
        $this->actingAs($bala)->get('/my-leave')->assertOk()->assertSeeInOrder(['14', 'Annual leave entitlement', '3', 'Annual leave taken', '11', 'Annual leave balance']);
        $this->assertNull($service->balance($this->employee('New'))['entitlement']);
    }

    public function test_form_is_private_and_hr_signs_it_to_approve(): void
    {
        $bala = $this->employee();
        $this->ask($bala)->assertSessionHasNoErrors();
        $leave = Leave::sole();

        $this->actingAs($bala)->get(route('leaves.form', $leave))->assertOk()
            ->assertSee('LEAVE FORM')->assertSee('Designer')->assertSee('Bluedale Media (M) Sdn. Bhd.')
            ->assertSee('data-testid="short-notice"', false) // annual leave with 5 days' notice
            ->assertDontSee('data-testid="leave-decision"', false);
        $this->actingAs($bala)->get(route('leaves.signature', [$leave, 'applicant']))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($this->employee('Chen'))->get(route('leaves.form', $leave))->assertForbidden();
        $this->actingAs($this->employee('Dina'))->get(route('leaves.signature', [$leave, 'applicant']))->assertForbidden();

        $this->actingAs($this->hr)->get('/admin/leaves')->assertSee('data-testid="review-leave"', false);
        $this->actingAs($this->hr)->get(route('leaves.form', $leave))->assertOk()->assertSee('data-testid="leave-decision"', false);
        $this->actingAs($this->hr)->post(route('admin.leaves.transition', [$leave, 'approve']), ['signature' => self::SIGNATURE])->assertSessionHasNoErrors();

        $leave->refresh();
        $this->assertSame('approved', $leave->status);
        $this->actingAs($bala)->get(route('leaves.signature', [$leave, 'approver']))->assertOk();
        $this->actingAs($bala)->get(route('leaves.form', $leave))->assertSee('Hr Person');
    }

    public function test_hr_recorded_leave_needs_no_signature_and_gets_days(): void
    {
        $bala = $this->employee();
        $this->actingAs($this->hr)->post('/admin/leaves', ['user_id' => $bala->id, 'type' => 'sick', 'start_date' => '2026-12-10',
            'end_date' => '2026-12-14', 'status' => 'pending'])->assertSessionHasNoErrors();
        $leave = Leave::sole();
        $this->assertSame(3, $leave->days); // Thu, Fri, Mon
        $this->actingAs($this->hr)->post(route('admin.leaves.transition', [$leave, 'approve']))->assertSessionHasNoErrors();
        $this->assertSame('approved', $leave->fresh()->status);
    }

    public function test_r27_decided_leave_older_than_a_month_moves_to_past_forms_per_employee(): void
    {
        $bala = $this->employee('Bala');
        $service = app(LeaveService::class);
        $old = $service->create(['user_id' => $bala->id, 'type' => 'annual', 'start_date' => '2026-10-05', 'end_date' => '2026-10-06', 'status' => 'approved'], $this->hr);
        $oldPending = $service->create(['user_id' => $bala->id, 'type' => 'annual', 'start_date' => '2026-10-12', 'end_date' => '2026-10-12', 'status' => 'pending'], $this->hr);
        $recent = $service->create(['user_id' => $bala->id, 'type' => 'annual', 'start_date' => '2026-11-16', 'end_date' => '2026-11-16', 'status' => 'approved'], $this->hr);

        $ids = fn ($r) => $r->viewData('leaves')->pluck('id')->sort()->values()->all();
        $this->assertSame([$oldPending->id, $recent->id], $ids($this->actingAs($this->hr)->get('/admin/leaves')->assertOk()));
        $this->assertSame([$old->id, $oldPending->id], $ids($this->get('/admin/leaves?month=2026-10'))); // a chosen month still shows it
        $past = $this->get('/admin/leaves?past=1')->assertOk()->assertSee('data-testid="past-employee"', false)->assertSee(route('leaves.form', $old));
        $this->assertSame([[$old->id]], $past->viewData('groups')->map(fn ($g) => $g->pluck('id')->all())->values()->all());
    }

    public function test_hr_filters_leave_by_person_including_people_who_left_and_staff_see_all_their_forms(): void
    {
        $bala = $this->employee('Bala');
        $gone = $this->employee('Gone Person', ['status' => 'inactive']);
        $service = app(LeaveService::class);
        foreach ([[$bala, '2026-03-02'], [$gone, '2026-04-06']] as [$u, $day]) {
            $service->create(['user_id' => $u->id, 'type' => 'annual', 'start_date' => $day, 'end_date' => $day, 'status' => 'approved'], $this->hr);
        }
        for ($i = 0; $i < 21; $i++) {
            $day = now()->subYears(2)->addDays($i * 7)->toDateString();
            $service->create(['user_id' => $bala->id, 'type' => 'unpaid', 'start_date' => $day, 'end_date' => $day, 'status' => 'approved'], $this->hr);
        }

        $this->actingAs($this->hr)->get('/admin/leaves')->assertOk()->assertSee('Gone Person');
        $page = $this->actingAs($this->hr)->get('/admin/leaves?user_id='.$gone->id)->assertOk();
        $this->assertSame([$gone->id], $page->viewData('leaves')->pluck('user_id')->unique()->values()->all());

        $this->actingAs($bala)->get('/my-leave')->assertOk()->assertSee('My leave forms (22)')->assertSee('page=2', false);
    }

    public function test_preview_counts_days_and_warns_about_notice_balance_and_key_holder(): void
    {
        $bala = $this->employee('Bala', ['annual_leave_days' => 3]);
        $siti = $this->employee('Siti');
        $service = app(LeaveService::class);
        $service->create(['user_id' => $siti->id, 'type' => 'sick', 'start_date' => '2026-12-15', 'end_date' => '2026-12-15', 'status' => 'approved'], $this->hr);

        // Today is Wed 9 Dec: Mon 14 to Fri 18 is 5 working days, 5 days' notice, over a 3-day balance, Siti off on the 15th.
        $this->actingAs($bala)->getJson(route('leaves.preview', ['start_date' => '2026-12-14', 'end_date' => '2026-12-18', 'type' => 'annual', 'key_holder_id' => $siti->id]))
            ->assertOk()->assertExactJson(['days' => 5, 'short_notice' => true, 'over_balance' => true, 'balance' => 3, 'not_eligible' => false, 'key_holder_away' => 'Siti']);
        // Unpaid leave a month ahead, a weekend only: nothing to warn about except no working days.
        $this->actingAs($bala)->getJson(route('leaves.preview', ['start_date' => '2027-01-09', 'end_date' => '2027-01-10', 'type' => 'unpaid']))
            ->assertOk()->assertJson(['days' => 0, 'short_notice' => false, 'over_balance' => false, 'key_holder_away' => null]);
        $this->actingAs($bala)->getJson(route('leaves.preview', ['start_date' => '2026-12-18', 'end_date' => '2026-12-14']))->assertStatus(422);
    }

    public function test_hr_exports_filters_by_type_and_sees_the_calendar(): void
    {
        $bala = $this->employee('Bala', ['employee_id' => '=CMD']);
        $service = app(LeaveService::class);
        $service->create(['user_id' => $bala->id, 'type' => 'annual', 'start_date' => '2026-12-14', 'end_date' => '2026-12-15', 'status' => 'approved'], $this->hr);
        $service->create(['user_id' => $bala->id, 'type' => 'sick', 'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'status' => 'pending'], $this->hr);

        $this->assertSame(['sick'], $this->actingAs($this->hr)->get('/admin/leaves?type=sick')->viewData('leaves')->pluck('type')->all());

        $csv = $this->actingAs($this->hr)->get('/admin/leaves/export?type=annual')->assertOk()->streamedContent();
        $this->assertStringContainsString("'=CMD,Bala", $csv); // formula cell neutralised
        $this->assertStringContainsString('"Annual Leave",2026-12-14,2026-12-15,2,approved', $csv);
        $this->assertStringNotContainsString('Medical Leave', $csv);

        $cal = $this->actingAs($this->hr)->get('/admin/leaves/calendar?month=2026-12')->assertOk()->assertSee('December 2026')->assertSee('<title>Leave calendar', false);
        $this->assertCount(1, $cal->viewData('days')['2026-12-15']);
        $this->assertCount(1, $cal->viewData('days')['2026-12-21']); // pending shows too
        $this->assertCount(0, $cal->viewData('days')['2026-12-16']);

        $this->actingAs($bala)->get('/admin/leaves/calendar')->assertForbidden();
        $this->actingAs($bala)->get('/admin/leaves/export')->assertForbidden();
    }
}
