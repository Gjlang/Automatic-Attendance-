<?php

namespace App\Services;

use App\Models\AttendanceDay;
use App\Models\Leave;
use App\Models\LeaveEntitlement;
use App\Models\LeaveType;
use App\Models\Setting;
use App\Models\User;
use App\Support\WorkingDays;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The leave board and the "whole year" sheet (Admin > Leave), in the layout of the office's paper LEAVE SUMMARY:
 * per employee and year the brought-forward days (B/F), the year's entitlement (AL), the entitlement earned to date
 * (ENT BTD), annual leave taken (ALT), medical leave taken (MCT), and per month the leave dates with a type code.
 * Also pending annual days, the balance and computed unpaid days (UnpaidLeave). Working days only, by the same rule
 * as LeaveService::workingDays (WorkingDays). A fixed number of queries for the whole company.
 *
 * Balance = carried forward (still valid) + entitlement - annual leave taken. Carried days are used first; days carried
 * in and not used by the year's expiry date (rules) stop counting after it.
 */
class LeaveBoardService
{
    /** Type codes of the paper sheet. Custom types: the initials of their name. */
    public const CODES = ['annual' => 'AL', 'emergency' => 'EL', 'sick' => 'MC', 'unpaid' => 'UL', 'medical_unpaid' => 'UL/MC',
        'emergency_unpaid' => 'UL/EL', 'other' => 'OL', 'no_check_in' => 'UL'];

    public const MONTHS = ['JAN', 'FEB', 'MAC', 'APR', 'MAY', 'JUNE', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];

    public function __construct(private DashboardService $dashboard) {}

    /**
     * The whole-year sheet (paper "LEAVE SUMMARY"): Admin > Leave > Whole year, its Excel, and the "Leave roster" tab
     * of the attendance Excel. People in attendance.exports.excel_excluded_emails (owners who do not take part) are
     * left out, as in the attendance Excel; they stay on the board. $by = who prints it ("Updated by" initials).
     */
    public function yearSheet(int $year, string $by = ''): array
    {
        $asOf = $year === (int) now()->year ? today() : Carbon::create($year, 12, 31);
        $board = $this->board($year, $asOf); // with unpaid (no check-in / check-out) days in the month cells
        $skip = array_map('strtolower', config('attendance.exports.excel_excluded_emails', []));
        $rows = $board['rows']->reject(fn ($r) => in_array(strtolower($r['user']->email), $skip, true))->values();

        return ['year' => $year, 'asOf' => $asOf, 'groups' => $rows->groupBy(fn ($r) => $r['group'] ?: 'OTHERS'), 'months' => self::MONTHS,
            'updatedBy' => strtoupper(implode('', array_map(fn ($w) => $w[0] ?? '', preg_split('/\s+/', trim($by), -1, PREG_SPLIT_NO_EMPTY))))]; // initials, as on the paper ("SB")
    }

    public static function code(string $type): string
    {
        return self::CODES[$type] ?? strtoupper(implode('', array_map(fn ($w) => $w[0], preg_split('/\s+/', trim(LeaveType::labels()[$type] ?? $type)))));
    }

    /** "Bluedale Integrated (M) Sdn Bhd" -> "BIMSB" (the paper sheet's group rows). */
    public static function companyCode(?string $company): string
    {
        return $company ? strtoupper(implode('', array_map(fn ($w) => trim($w, '()')[0] ?? '', preg_split('/\s+/', trim($company))))) : '';
    }

    /** "16, 19 & 20" */
    public static function dayList(array $days): string
    {
        $days = array_map('intval', $days);

        return count($days) > 1 ? implode(', ', array_slice($days, 0, -1)).' & '.end($days) : (string) ($days[0] ?? '');
    }

    // ---------- rules (per year, Admin > Leave > Rules) ----------

    /** @return array{default_days: ?int, carry_max: ?int, carry_expires: ?string, carry_applied_at: ?string, carry_applied_by: ?string} */
    public function rules(int $year): array
    {
        $all = (array) Setting::get('leave_year_rules', []);

        return ((array) ($all[(string) $year] ?? [])) + ['default_days' => null, 'carry_max' => null, 'carry_expires' => null,
            'carry_applied_at' => null, 'carry_applied_by' => null];
    }

    public function saveRules(int $year, array $rules, User $actor, string $reason): void
    {
        $all = (array) Setting::get('leave_year_rules', []);
        $old = $this->rules($year);
        $new = array_merge($old, array_intersect_key($rules, array_flip(['default_days', 'carry_max', 'carry_expires', 'carry_applied_at', 'carry_applied_by'])));
        if ($new == $old) {
            return;
        }
        $all[(string) $year] = $new;
        ksort($all);
        Setting::put('leave_year_rules', $all, $actor->id);
        ActivityLogger::audit('leave_rules.updated', null, ['year' => $year] + $old, ['year' => $year] + $new, $reason);
    }

    // ---------- people and entitlements ----------

    /** Employees on the board for a year: active, may use attendance, not archived before the year started. */
    public function people(int $year): Collection
    {
        return User::permission('use-attendance')->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('archived_at')->orWhereDate('archived_at', '>=', "{$year}-01-01"))
            ->with(['department', 'workSchedule'])->get();
    }

    /** Owners and others who do not take annual leave, unless HR switched them on for the year. */
    public static function eligibleByDefault(User $user): bool
    {
        return ! in_array(strtolower($user->email), array_map('strtolower', config('attendance.leave.not_eligible_emails', [])), true);
    }

    /** @return array{eligible: bool, entitled: ?int, carried: int, note: ?string, saved: bool} */
    public function entitlement(User $user, int $year, ?LeaveEntitlement $row = null, bool $lookup = true): array
    {
        $row ??= $lookup ? LeaveEntitlement::where('user_id', $user->id)->where('year', $year)->first() : null;
        // No row yet: the current year reads the R12 field users.annual_leave_days, any year the rule's default.
        $entitled = $row ? $row->entitled_days
            : ($year === (int) now()->year && $user->annual_leave_days !== null ? (int) $user->annual_leave_days : $this->rules($year)['default_days']);

        return ['eligible' => $row ? $row->eligible : self::eligibleByDefault($user), 'entitled' => $entitled === null ? null : (int) $entitled,
            'carried' => (int) ($row?->carried_forward_days ?? 0), 'note' => $row?->note, 'saved' => (bool) $row];
    }

    // ---------- the board ----------

    /**
     * Everyone's figures for a year as on $asOf (default today). With $withUnpaid the computed unpaid days are added
     * (one pass over attendance for the elapsed part of the year).
     *
     * @return array{year: int, as_of: Carbon, rules: array, rows: Collection}
     */
    public function board(int $year, ?Carbon $asOf = null, bool $withUnpaid = true, ?Collection $users = null): array
    {
        $asOf = ($asOf ?? today())->copy()->startOfDay();
        $from = Carbon::create($year, 1, 1)->startOfDay();
        $to = $from->copy()->endOfYear()->startOfDay();
        $users ??= $this->people($year);
        $rules = $this->rules($year);
        $rows = LeaveEntitlement::whereIn('user_id', $users->pluck('id'))->where('year', $year)->get()->keyBy('user_id');
        $leaves = Leave::whereIn('user_id', $users->pluck('id'))->whereIn('status', ['approved', 'pending'])
            ->whereDate('start_date', '<=', $to)->whereDate('end_date', '>=', $from)->orderBy('start_date')->get()->groupBy('user_id');
        $lastCompany = Leave::whereIn('user_id', $users->pluck('id'))->whereNotNull('company')->orderBy('id')->get(['user_id', 'company'])
            ->keyBy('user_id')->map->company; // latest leave form's company (last one wins)
        $work = new WorkingDays($users, $from, $to);
        $unpaid = $withUnpaid ? $this->unpaid($from, $asOf->copy()->min($to)) : collect(); // today counts once its working hours are over

        $result = $users->map(function (User $u) use ($year, $from, $to, $asOf, $rules, $rows, $leaves, $lastCompany, $work, $unpaid) {
            $e = $this->entitlement($u, $year, $rows->get($u->id), false);
            $months = array_fill(1, 12, []);
            $alt = $mct = $pending = $altByExpiry = 0;
            $expires = $rules['carry_expires'];
            foreach ($leaves->get($u->id, collect()) as $l) {
                $dates = $work->dates($u, $l->start_date->max($from), $l->end_date->min($to), $l->start_date);
                if ($l->status === 'pending') {
                    $pending += in_array($l->type, Leave::ANNUAL_TYPES, true) ? count($dates) : 0;

                    continue;
                }
                foreach ($dates as $date) {
                    $months[(int) substr($date, 5, 2)][$l->type][] = (int) substr($date, 8, 2);
                }
                if (in_array($l->type, Leave::ANNUAL_TYPES, true)) {
                    $alt += count($dates);
                    $altByExpiry += $expires ? count(array_filter($dates, fn ($d) => $d <= $expires)) : 0;
                }
                $mct += in_array($l->type, Leave::MEDICAL_TYPES, true) ? count($dates) : 0;
            }
            // Carried days are used first; after the expiry date only the part used by then still counts.
            $carried = $expires && $asOf->toDateString() > $expires ? min($e['carried'], $altByExpiry) : $e['carried'];
            $company = $u->company ?: $lastCompany->get($u->id);
            $unpaidDates = $unpaid->get($u->id, []);
            foreach ($unpaidDates as $date) { // unpaid leave (no check-in / check-out) in the month cells too: "8 & 9 - UL"
                $months[(int) substr($date, 5, 2)]['no_check_in'][] = (int) substr($date, 8, 2);
            }

            return [
                'user' => $u,
                'company' => $company,
                'group' => self::companyCode($company),
                'join_date' => $u->join_date ?? $u->created_at,
                'eligible' => $e['eligible'],
                'entitled' => $e['entitled'],
                'carried' => $e['carried'],
                'carried_valid' => $carried,
                'note' => $e['note'],
                'saved' => $e['saved'],
                'ent_btd' => $e['eligible'] && $e['entitled'] !== null ? $this->earnedToDate($e['entitled'], $u, $year, $asOf) : null,
                'alt' => $alt,
                'mct' => $mct,
                'pending' => $pending,
                'balance' => $e['eligible'] && $e['entitled'] !== null ? $carried + $e['entitled'] - $alt : null,
                'unpaid' => count($unpaidDates),
                'unpaid_dates' => $unpaidDates,
                // Per month: one line per type, "16, 19 & 20 - AL", in order of the first day.
                'cells' => array_map(fn ($types) => collect($types)->sortBy(fn ($days) => min($days))
                    ->map(fn ($days, $type) => self::dayList($days).' - '.self::code($type))->values()->all(), $months),
            ];
        });

        $order = array_flip(array_map([self::class, 'companyCode'], config('attendance.leave.companies')));

        return ['year' => $year, 'as_of' => $asOf, 'rules' => $rules,
            'rows' => $result->sortBy([fn ($a, $b) => ($order[$a['group']] ?? 99) <=> ($order[$b['group']] ?? 99), fn ($a, $b) => strcasecmp($a['user']->name, $b['user']->name)])->values()];
    }

    /**
     * ENT BTD: the entitlement earned up to $asOf, by completed months since the later of 1 January and the join
     * month (the paper sheet: 20 days on 8 December = 20 x 11 / 12 = 18). Past years: all of it; future years: 0.
     */
    public function earnedToDate(int $entitled, User $user, int $year, Carbon $asOf): int
    {
        $startMonth = $user->join_date && $user->join_date->year === $year ? $user->join_date->month : 1;
        $months = 13 - $startMonth;
        $done = match (true) {
            $asOf->year > $year => $months,
            $asOf->year < $year => 0,
            default => max(0, min($months, $asOf->month - $startMonth)),
        };

        return (int) floor($entitled * $done / $months);
    }

    /** One person's balance box (leave form, My leave). */
    public function forUser(User $user, int $year): array
    {
        return $this->board($year, null, false, collect([$user->loadMissing(['department', 'workSchedule'])]))['rows']->first();
    }

    /**
     * Computed unpaid days (no check-in / check-out) per employee between two dates, from the dashboard rules.
     *
     * @return Collection<int, list<string>> user_id => dates
     */
    public function unpaid(Carbon $from, Carbon $to): Collection
    {
        if ($to->lt($from)) {
            return collect();
        }

        // Same people as the attendance Excel: owners in excel_excluded_emails never, and accounts without the Employee
        // role (office admins who may scan) only when they scanned in the period.
        $skip = array_map('strtolower', config('attendance.exports.excel_excluded_emails', []));
        $rows = $this->dashboard->rows($from, $to, [])->where('status', 'absent')
            ->reject(fn ($r) => in_array(strtolower((string) $r['email']), $skip, true));
        $ids = $rows->pluck('user_id')->unique()->values();
        $counted = User::whereIn('id', $ids)->whereHas('roles', fn ($q) => $q->where('name', 'Employee'))->pluck('id')
            ->merge(AttendanceDay::whereIn('user_id', $ids)->whereBetween('work_date', [$from->toDateString(), $to->toDateString().' 23:59:59'])->pluck('user_id'))
            ->flip();

        return $rows->filter(fn ($r) => $counted->has($r['user_id']))->groupBy('user_id')
            ->map(fn ($g) => $g->pluck('date')->sort()->values()->all());
    }

    // ---------- saving ----------

    /**
     * Saves the board for a year. Only changed people are written; each change goes to the audit log with before /
     * after and the reason. The current year also updates users.annual_leave_days (the R12 field).
     *
     * @param  array<int, array{eligible?: mixed, entitled_days?: ?int, carried_forward_days?: ?int, note?: ?string, company?: ?string, join_date?: ?string}>  $input
     */
    public function save(int $year, array $input, User $actor, string $reason): int
    {
        $changed = 0;
        $users = User::whereIn('id', array_keys($input))->get()->keyBy('id');
        foreach ($input as $userId => $v) {
            $user = $users->get($userId);
            if (! $user) {
                continue;
            }
            $e = $this->entitlement($user, $year);
            $old = ['eligible' => $e['eligible'], 'entitled_days' => $e['entitled'], 'carried_forward_days' => $e['carried'], 'note' => $e['note'],
                'company' => $user->company, 'join_date' => $user->join_date?->toDateString()];
            $new = ['eligible' => ! empty($v['eligible']), 'entitled_days' => ($v['entitled_days'] ?? '') === '' ? null : (int) $v['entitled_days'],
                'carried_forward_days' => (int) ($v['carried_forward_days'] ?? 0), 'note' => ($v['note'] ?? '') === '' ? null : $v['note'],
                'company' => ($v['company'] ?? '') === '' ? null : $v['company'], 'join_date' => ($v['join_date'] ?? '') === '' ? null : $v['join_date']];
            if ($new == $old) {
                continue;
            }
            LeaveEntitlement::updateOrCreate(['user_id' => $user->id, 'year' => $year], [
                'eligible' => $new['eligible'], 'entitled_days' => $new['entitled_days'], 'carried_forward_days' => $new['carried_forward_days'],
                'note' => $new['note'], 'updated_by' => $actor->id,
            ]);
            $user->forceFill(['company' => $new['company'], 'join_date' => $new['join_date']]
                + ($year === (int) now()->year ? ['annual_leave_days' => $new['entitled_days']] : []))->save();
            $keys = array_flip(array_filter(array_keys($new), fn ($k) => $new[$k] != $old[$k]));
            ActivityLogger::audit('leave_entitlement.updated', $user, ['year' => $year] + array_intersect_key($old, $keys),
                ['year' => $year] + array_intersect_key($new, $keys), $reason);
            $changed++;
        }

        return $changed;
    }

    // ---------- carry forward ("Start next year") ----------

    /**
     * What "Start next year" would carry from $year into $year + 1: each eligible person's unused balance at the end
     * of $year, capped by the next year's rule (carry_max). Nothing is written.
     *
     * @return Collection<int, array{user: User, unused: int, carry: int, current: ?int}>
     */
    public function carryPreview(int $year): Collection
    {
        $cap = $this->rules($year + 1)['carry_max'];
        $board = $this->board($year, Carbon::create($year, 12, 31), false);
        $next = LeaveEntitlement::whereIn('user_id', $board['rows']->pluck('user.id'))->where('year', $year + 1)->get()->keyBy('user_id');

        return $board['rows']->filter(fn ($r) => $r['eligible'] && $r['balance'] !== null)->map(fn ($r) => [
            'user' => $r['user'],
            'unused' => $r['balance'],
            'carry' => max(0, $cap === null ? $r['balance'] : min($r['balance'], (int) $cap)),
            'current' => $next->get($r['user']->id)?->carried_forward_days,
        ])->values();
    }

    /**
     * Applies carry-forward into $year + 1 with the (possibly adjusted) values. It SETS the carried days, never adds
     * them, so running it again gives the same result. New rows for $year + 1 copy eligibility and entitlement
     * (or the next year's default). Each person is audited; the year's rules record when and by whom.
     *
     * @param  array<int, int|string>  $values  user_id => days
     */
    public function carryApply(int $year, array $values, User $actor, string $reason): int
    {
        $allowed = $this->carryPreview($year)->keyBy(fn ($p) => $p['user']->id);
        $next = $year + 1;
        $default = $this->rules($next)['default_days'];
        $n = 0;
        foreach ($values as $userId => $days) {
            $p = $allowed->get((int) $userId);
            if (! $p || ! is_numeric($days) || (int) $days < 0 || (int) $days > 365) {
                throw ValidationException::withMessages(['carry' => 'Carry-forward days must be whole numbers from 0 for eligible employees.']);
            }
            $row = LeaveEntitlement::firstOrNew(['user_id' => $p['user']->id, 'year' => $next]);
            $old = $row->exists ? $row->carried_forward_days : null;
            if (! $row->exists) {
                $now = $this->entitlement($p['user'], $year);
                $row->fill(['eligible' => $now['eligible'], 'entitled_days' => $default ?? $now['entitled']]);
            }
            $row->fill(['carried_forward_days' => (int) $days, 'updated_by' => $actor->id])->save();
            if ($old !== (int) $days) {
                ActivityLogger::audit('leave_carry_forward.applied', $p['user'], ['year' => $next, 'carried_forward_days' => $old],
                    ['year' => $next, 'carried_forward_days' => (int) $days, 'from_year' => $year], $reason);
            }
            $n++;
        }
        $this->saveRules($next, ['carry_applied_at' => now()->toDateTimeString(), 'carry_applied_by' => $actor->name], $actor, $reason);

        return $n;
    }
}
