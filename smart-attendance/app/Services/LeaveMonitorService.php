<?php

namespace App\Services;

use App\Models\Leave;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Support\WorkingDays;
use Illuminate\Support\Carbon;

/**
 * Content of the Monday 09:00 "leave monitor" email: who is on approved leave this week (Mon-Fri), requests waiting
 * for HR, low or negative annual leave balances, carried-forward days about to expire, last week's unpaid days
 * (no check-in / check-out), and a link to the year board.
 */
class LeaveMonitorService
{
    public function __construct(private LeaveBoardService $board) {}

    public function build(Carbon $today): array
    {
        $monday = $today->copy()->startOfWeek();
        $friday = $monday->copy()->addDays(4);
        $year = (int) $today->year;
        $labels = LeaveType::labels();
        $people = $this->board->people($year)->keyBy('id');
        $fmt = fn (array $dates) => LeaveBoardService::dayList(array_map(fn ($d) => substr($d, 8, 2), $dates))
            .' '.Carbon::parse(end($dates))->format('M');

        // This week, approved, working days only.
        $week = Leave::with('user')->where('status', 'approved')->whereDate('start_date', '<=', $friday)->whereDate('end_date', '>=', $monday)
            ->orderBy('start_date')->get();
        $work = new WorkingDays($week->pluck('user')->filter()->unique('id')->values(), $monday, $friday);
        $onLeave = $week->filter(fn ($l) => $l->user)->map(function ($l) use ($work, $monday, $friday, $labels, $fmt) {
            $dates = $work->dates($l->user, $l->start_date->max($monday), $l->end_date->min($friday), $l->start_date);

            return $dates ? ['name' => $l->user->label(), 'type' => $labels[$l->type] ?? $l->type, 'days' => $fmt($dates)] : null;
        })->filter()->values()->all();

        $pending = Leave::with('user')->where('status', 'pending')->orderBy('start_date')->get()->map(fn ($l) => [
            'name' => $l->user?->label(), 'type' => $labels[$l->type] ?? $l->type,
            'dates' => $l->start_date->format('d M').($l->end_date->ne($l->start_date) ? ' - '.$l->end_date->format('d M') : ''),
            'days' => $l->days, 'sent' => $l->created_at?->format('d M'),
        ])->all();

        $board = $this->board->board($year, $today, false);
        $low = (int) Setting::get('leave_low_balance_days');
        $lowBalances = $board['rows']->filter(fn ($r) => $r['eligible'] && $r['balance'] !== null && $r['balance'] <= $low)
            ->sortBy('balance')->map(fn ($r) => ['name' => $r['user']->label(), 'balance' => $r['balance']])->values()->all();

        // Carried days not yet used, expiring within 31 days (carried days are used first).
        $expires = $board['rules']['carry_expires'];
        $expiring = [];
        if ($expires && $expires >= $today->toDateString() && $expires <= $today->copy()->addDays(31)->toDateString()) {
            $expiring = $board['rows']->filter(fn ($r) => $r['eligible'] && $r['carried'] > $r['alt'])
                ->map(fn ($r) => ['name' => $r['user']->label(), 'days' => $r['carried'] - $r['alt'], 'expires' => Carbon::parse($expires)->format('d M Y')])
                ->values()->all();
        }

        $lastMonday = $monday->copy()->subWeek();
        $unpaid = $this->board->unpaid($lastMonday, $lastMonday->copy()->addDays(4))
            ->filter(fn ($dates, $id) => $people->has($id))
            ->map(fn ($dates, $id) => ['name' => $people[$id]->label(), 'count' => count($dates), 'days' => $fmt($dates)])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        return [
            'week' => $monday->format('d M').' - '.$friday->format('d M Y'),
            'last_week' => $lastMonday->format('d M').' - '.$lastMonday->copy()->addDays(4)->format('d M Y'),
            'on_leave' => $onLeave,
            'pending' => $pending,
            'low_balances' => $lowBalances,
            'low_threshold' => $low,
            'expiring' => $expiring,
            'unpaid' => $unpaid,
            'board_url' => route('admin.leave-board.year', ['year' => $year]),
            'summary' => count($onLeave).' on leave, '.count($pending).' pending, '.count($lowBalances).' low balance, '.count($unpaid).' with unpaid days',
        ];
    }
}
