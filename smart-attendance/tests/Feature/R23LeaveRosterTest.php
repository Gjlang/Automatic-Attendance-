<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Leave;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Services\LeaveBoardService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** R23: the leave roster's month boxes are the leave records; rows can be ordered inside each company. */
class R23LeaveRosterTest extends TestCase
{
    use RefreshDatabase;

    private User $hr;

    private User $gilang;

    private User $aisha;

    private User $bala;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        WorkSchedule::create(['name' => 'Office', 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10,
            'working_days' => [1, 2, 3, 4, 5], 'is_default' => true]);
        Carbon::setTestNow('2026-12-09 10:00:00');
        Notification::fake();
        Mail::fake();
        $company = config('attendance.leave.companies')[0];
        $make = fn (string $name, string $id) => tap(User::factory()->create(['name' => $name, 'employee_id' => $id, 'company' => $company,
            'annual_leave_days' => 14, 'created_at' => '2025-01-01 08:00:00']))->assignRole('Employee');
        $this->hr = User::factory()->create(['name' => 'Hr Person'])->assignRole('HR Admin');
        $this->gilang = $make('Gilang', 'GV');
        $this->aisha = $make('Aisha', 'AA');
        $this->bala = $make('Bala', 'BB');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The roster form as the page sends it: every row's fields, plus the changed month boxes. */
    private function save(array $cells, array $order = [], int $year = 2026, ?User $as = null)
    {
        $rows = app(LeaveBoardService::class)->board($year, null, false)['rows']->mapWithKeys(fn ($r) => [$r['user']->id => [
            'eligible' => $r['eligible'] ? 1 : 0, 'entitled_days' => $r['entitled'], 'carried_forward_days' => $r['carried'],
            'note' => $r['note'], 'company' => $r['user']->company, 'join_date' => $r['user']->join_date?->toDateString(),
        ] + (isset($order[$r['user']->id]) ? ['order' => $order[$r['user']->id]] : [])])->all();

        return $this->actingAs($as ?? $this->hr)->post(route('admin.leave-board.save'),
            ['year' => $year, 'reason' => 'Paper roster', 'rows' => $rows, 'cells' => $cells]);
    }

    private function edit(User $u, int $month, int $year = 2026): string
    {
        return app(LeaveBoardService::class)->board($year, null, false)['rows']->firstWhere('user.id', $u->id)['edit'][$month];
    }

    public function test_typing_15_al_creates_approved_leave_and_everything_follows(): void
    {
        $this->save([$this->gilang->id => [12 => '15 - AL']])->assertSessionHasNoErrors()->assertSessionHas('status');
        $leave = Leave::sole();
        $this->assertSame(['annual', 'approved', '2026-12-15', '2026-12-15', 1], [$leave->type, $leave->status,
            $leave->start_date->toDateString(), $leave->end_date->toDateString(), $leave->days]);
        $this->assertSame('15 - AL', $this->edit($this->gilang, 12));
        $this->assertSame(1, app(\App\Services\LeaveService::class)->balance($this->gilang, 2026)['taken']);
        $this->actingAs($this->hr)->get(route('admin.leaves.index'))->assertSee('Recorded on the leave roster');
        $log = AuditLog::where('action', 'leave_roster.cell_updated')->sole();
        $this->assertSame(['Paper roster', '', '15 - AL'], [$log->reason, $log->old_values['leave'], $log->new_values['leave']]);

        // Retype: AL -> MC cancels the annual leave and records medical leave.
        $this->save([$this->gilang->id => [12 => '15 - MC']])->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 'annual'], [$leave->fresh()->status, $leave->type]);
        $this->assertSame('15 - MC', $this->edit($this->gilang, 12));
        $this->assertSame(0, app(\App\Services\LeaveService::class)->balance($this->gilang, 2026)['taken']);

        // Empty box: the leave is cancelled, nothing left on the roster.
        $this->save([$this->gilang->id => [12 => '']])->assertSessionHasNoErrors();
        $this->assertSame(0, Leave::where('status', 'approved')->count());
        $this->assertSame('', $this->edit($this->gilang, 12));
    }

    public function test_runs_become_one_record_and_removing_a_middle_day_splits_it(): void
    {
        $this->save([$this->aisha->id => [12 => '14, 15 & 16 - AL; 18 - EL']])->assertSessionHasNoErrors();
        $this->assertSame([['2026-12-14', '2026-12-16', 3, 'annual'], ['2026-12-18', '2026-12-18', 1, 'emergency']],
            Leave::orderBy('start_date')->get()->map(fn ($l) => [$l->start_date->toDateString(), $l->end_date->toDateString(), $l->days, $l->type])->all());

        $this->save([$this->aisha->id => [12 => '14 & 16 - AL; 18 - EL']])->assertSessionHasNoErrors();
        $this->assertSame([['2026-12-14', '2026-12-14', 1], ['2026-12-16', '2026-12-16', 1], ['2026-12-18', '2026-12-18', 1]],
            Leave::where('status', 'approved')->orderBy('start_date')->get()->map(fn ($l) => [$l->start_date->toDateString(), $l->end_date->toDateString(), $l->days])->all());
        $this->assertSame('14 & 16 - AL; 18 - EL', $this->edit($this->aisha, 12));
    }

    public function test_past_records_can_be_added_and_changed(): void
    {
        $this->save([$this->bala->id => [3 => '3, 4 - MC']], [], 2025)->assertSessionHasNoErrors();
        $this->assertSame(['sick', '2025-03-03', 2], [Leave::sole()->type, Leave::sole()->start_date->toDateString(), Leave::sole()->days]);
        $this->assertSame('3 & 4 - MC', $this->edit($this->bala, 3, 2025));
    }

    public function test_bad_input_saves_nothing(): void
    {
        $this->save([$this->gilang->id => [12 => '15 AL']])->assertSessionHasErrors('cells');
        $this->save([$this->gilang->id => [12 => '12 - AL']])->assertSessionHasErrors('cells'); // Saturday
        $this->save([$this->gilang->id => [12 => '15 - ZZ']])->assertSessionHasErrors('cells');
        $this->save([$this->gilang->id => [12 => '15 - AL; 15 - MC']])->assertSessionHasErrors('cells');
        // A good box and a bad one in the same save: neither is saved.
        $this->save([$this->aisha->id => [12 => '15 - AL'], $this->gilang->id => [12 => '13 - AL']])->assertSessionHasErrors('cells');
        $this->assertSame(0, Leave::count());

        // A pending request on that day is decided on Leave records, never overwritten.
        Leave::create(['user_id' => $this->gilang->id, 'type' => 'annual', 'start_date' => '2026-12-15', 'end_date' => '2026-12-15', 'status' => 'pending', 'days' => 1]);
        $this->save([$this->gilang->id => [12 => '15 - AL']])->assertSessionHasErrors('cells');
        $this->assertSame(1, Leave::count());

        // Nobody changes their own leave on the roster.
        $own = User::factory()->create(['name' => 'Self', 'company' => config('attendance.leave.companies')[0]])->assignRole(['HR Admin', 'Employee']);
        $this->save([$own->id => [12 => '17 - AL']], [], 2026, $own)->assertSessionHasErrors();
        $this->assertSame(1, Leave::count());
    }

    public function test_rows_move_inside_their_company_and_print_follows(): void
    {
        $board = fn () => app(LeaveBoardService::class)->board(2026, null, false)['rows']->pluck('user.name')
            ->filter(fn ($n) => in_array($n, ['Aisha', 'Bala', 'Gilang'], true))->values()->all();
        $this->assertSame(['Aisha', 'Bala', 'Gilang'], $board()); // A-Z at first
        $this->actingAs($this->hr)->get(route('admin.leave-board.index', ['edit' => 1]))->assertSee('data-move="up"', false)
            ->assertSee('name="rows['.$this->gilang->id.'][order]"', false)->assertSee('GV - Gilang');

        $this->save([], [$this->gilang->id => 1, $this->aisha->id => 2, $this->bala->id => 3])->assertSessionHasNoErrors();
        $this->assertSame(['Gilang', 'Aisha', 'Bala'], $board());
        $this->assertSame(1, $this->gilang->fresh()->roster_order);
        $log = AuditLog::where('action', 'leave_roster.reordered')->sole();
        $this->assertSame('Paper roster', $log->reason);
        $sheet = app(LeaveBoardService::class)->yearSheet(2026);
        $this->assertSame(['Gilang', 'Aisha', 'Bala'], collect($sheet['groups']->first())->pluck('user.name')
            ->filter(fn ($n) => in_array($n, ['Aisha', 'Bala', 'Gilang'], true))->values()->all()); // print + Excel

        // Same order again: nothing written.
        $this->save([], [$this->gilang->id => 1, $this->aisha->id => 2, $this->bala->id => 3]);
        $this->assertSame(1, AuditLog::where('action', 'leave_roster.reordered')->count());
        // While searching there are no arrows (a partial list cannot be ordered).
        $this->actingAs($this->hr)->get(route('admin.leave-board.index', ['q' => 'Gil', 'edit' => 1]))->assertDontSee('data-move="up"', false);
    }

    public function test_roster_is_a_tidy_sheet_until_edit_roster_is_clicked(): void
    {
        $this->save([$this->gilang->id => [12 => '15 - AL']])->assertSessionHasNoErrors();

        $view = $this->actingAs($this->hr)->get(route('admin.leave-board.index', ['year' => 2026]))->assertOk()
            ->assertSee('data-testid="roster-edit"', false)->assertSee('15 - AL')
            ->assertDontSee('<textarea', false)->assertDontSee('data-move="up"', false)->assertDontSee('Save changes');

        $this->get(route('admin.leave-board.index', ['year' => 2026, 'edit' => 1]))->assertOk()
            ->assertSee('data-testid="roster-done"', false)->assertSee('<textarea', false)->assertSee('Save changes');
    }
}
