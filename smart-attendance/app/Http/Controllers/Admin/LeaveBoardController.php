<?php

namespace App\Http\Controllers\Admin;

use App\Exports\LeaveYearExport;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\ActivityLogger;
use App\Services\LeaveBoardService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

/** Admin > Leave: Leave board (editable), Whole year (the paper "LEAVE SUMMARY" layout), Rules and Start next year. */
class LeaveBoardController extends Controller
{
    public function __construct(private LeaveBoardService $board) {}

    public function index(Request $request)
    {
        $this->allow($request);
        $year = $this->pickYear($request);
        $q = trim((string) $request->query('q', ''));
        $board = $this->board->board($year);
        if ($q !== '') {
            $board['rows'] = $board['rows']->filter(fn ($r) => stripos($r['user']->name, $q) !== false || stripos((string) $r['user']->employee_id, $q) !== false)->values();
        }

        return view('admin.leave-board.index', $board + ['q' => $q, 'companies' => config('attendance.leave.companies'), 'tab' => 'board']);
    }

    public function save(Request $request)
    {
        $this->allow($request);
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'rows' => ['required', 'array', 'max:1000'],
            'rows.*.eligible' => ['nullable', 'boolean'],
            'rows.*.entitled_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'rows.*.carried_forward_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'rows.*.note' => ['nullable', 'string', 'max:200'],
            'rows.*.company' => ['nullable', 'string', 'max:100'],
            'rows.*.join_date' => ['nullable', 'date_format:Y-m-d'],
            'rows.*.order' => ['nullable', 'integer', 'min:1', 'max:1000'],
            // R23: the month cells, e.g. "15 - AL" (only changed cells are sent); they become real leave records.
            'cells' => ['nullable', 'array', 'max:1000'],
            'cells.*' => ['array'],
            'cells.*.*' => ['nullable', 'string', 'max:300'],
        ]);
        [$year, $user, $reason] = [(int) $data['year'], $request->user(), $data['reason']];
        // One transaction: a cell that cannot be saved (pending request, not a working day...) saves nothing.
        [$moved, $n, $leaves] = \Illuminate\Support\Facades\DB::transaction(fn () => [
            $this->board->reorder($year, $data['rows'], $user, $reason),
            $this->board->save($year, $data['rows'], $user, $reason),
            $this->board->saveCells($year, $data['cells'] ?? [], $user, $reason),
        ]);
        $done = array_filter([$n ? "{$n} employee(s) changed" : null, $leaves ? "{$leaves} leave record(s) created, changed or cancelled" : null,
            $moved ? 'row order saved' : null]);

        return back()->with('status', $done ? 'Saved: '.implode(', ', $done).'.' : 'Nothing changed.');
    }

    /** The paper sheet: months across, one row per employee grouped by company. Read-only, so Management may see it too. */
    public function year(Request $request)
    {
        $this->allowView($request);
        $year = $this->pickYear($request);

        return view('admin.leave-board.year', $this->board->yearSheet($year, $request->user()->name) + ['tab' => 'year', 'print' => $request->boolean('print')]);
    }

    public function export(Request $request)
    {
        $this->allowView($request);
        $year = $this->pickYear($request);
        ActivityLogger::access('leave_board', null, 'exported');

        return Excel::download(new LeaveYearExport($this->board->yearSheet($year, $request->user()->name)), "leave-summary-{$year}.xlsx", ExcelFormat::XLSX, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function rules(Request $request)
    {
        $this->allow($request);
        $year = $this->pickYear($request);

        return view('admin.leave-board.rules', [
            'tab' => 'rules', 'year' => $year, 'unpaidFrom' => Setting::get('unpaid_from'), 'rules' => $this->board->rules($year), 'nextRules' => $this->board->rules($year + 1),
            'preview' => $request->boolean('preview') ? $this->board->carryPreview($year) : null,
        ]);
    }

    public function saveRules(Request $request)
    {
        $this->allow($request);
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'default_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'carry_max' => ['nullable', 'integer', 'min:0', 'max:365'],
            'carry_expires' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $int = fn ($k) => isset($data[$k]) ? (int) $data[$k] : null;
        $rules = ['default_days' => $int('default_days'), 'carry_max' => $int('carry_max'), 'carry_expires' => $data['carry_expires'] ?? null];
        $this->board->saveRules((int) $data['year'], $rules, $request->user(), $data['reason']);

        return back()->with('status', 'Rules for '.$data['year'].' saved.');
    }

    /** The company-wide date from which a missing check-in counts as unpaid leave (empty = from each start date). */
    public function saveUnpaidFrom(Request $request)
    {
        $this->allow($request);
        $data = $request->validate([
            'unpaid_from' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $old = Setting::get('unpaid_from');
        $new = $data['unpaid_from'] ?? null;
        if ($old !== $new) {
            Setting::put('unpaid_from', $new, $request->user()->id);
            ActivityLogger::audit('settings.updated', null, ['unpaid_from' => $old], ['unpaid_from' => $new], $data['reason']);
        }

        return back()->with('status', $new ? 'Unpaid leave (no check-in / check-out) now counts from '.Carbon::parse($new)->format('d M Y').'.' : 'Unpaid leave (no check-in / check-out) counts from each person\'s start date.');
    }

    public function carry(Request $request)
    {
        $this->allow($request);
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'carry' => ['required', 'array'],
            'carry.*' => ['required', 'integer', 'min:0', 'max:365'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $n = $this->board->carryApply((int) $data['year'], $data['carry'], $request->user(), $data['reason']);

        return redirect()->route('admin.leave-board.index', ['year' => $data['year'] + 1])
            ->with('status', "Carry-forward into ".($data['year'] + 1)." applied for {$n} employee(s).");
    }

    private function pickYear(Request $request): int
    {
        $y = (int) $request->query('year', $request->route('year') ?? now()->year);

        return $y >= 2000 && $y <= 2100 ? $y : (int) now()->year;
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-employees'), 403);
    }

    /** Whole year (view, print, Excel): HR / Super Admin, and the read-only Management role (e.g. HODs). */
    private function allowView(Request $request): void
    {
        abort_unless($request->user()->can('manage-employees') || $request->user()->can('view-reports'), 403);
    }
}
