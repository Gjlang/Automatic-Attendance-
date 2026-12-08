<?php

namespace App\Services;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\Department;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Reports built from attendance_days (what attendance:close-day and the scan flow produce), so totals reconcile
 * with the dashboard. Each report: title, columns, rows, totals, and the filters used.
 */
class ReportService
{
    public const TYPES = [
        'daily' => 'Daily attendance',
        'weekly' => 'Weekly attendance',
        'monthly' => 'Monthly attendance',
        'late' => 'Late arrivals',
        'absences' => 'Absences',
        'hours' => 'Working hours',
        'verification_failures' => 'Verification failures',
    ];

    public const ATTENDED = ['present', 'late', 'missing_checkout'];

    public const ABSENT = ['absent', 'authorized_absence', 'on_leave'];

    /** @param array{from?:string,to?:string,department_id?:int,user_id?:int,status?:string} $f */
    public function run(string $type, array $f, bool $withScores = false): array
    {
        $f = $this->normalise($f);

        $report = match ($type) {
            'daily' => $this->daily($f),
            'weekly' => $this->grouped($f, fn (Carbon $d) => $d->copy()->startOfWeek()->toDateString(), 'Week of'),
            'monthly' => $this->grouped($f, fn (Carbon $d) => $d->format('Y-m'), 'Month'),
            'late' => $this->late($f),
            'absences' => $this->absences($f),
            'hours' => $this->hours($f),
            'verification_failures' => $this->failures($f, $withScores),
        };

        return $report + [
            'type' => $type,
            'title' => self::TYPES[$type],
            'filters' => $this->describe($f),
            'raw_filters' => $f,
            'generated_at' => now()->toDateTimeString(),
        ];
    }

    public function normalise(array $f): array
    {
        $f['from'] = ! empty($f['from']) ? $f['from'] : today()->startOfMonth()->toDateString();
        $f['to'] = ! empty($f['to']) ? $f['to'] : today()->toDateString();

        return array_filter($f, fn ($v) => $v !== null && $v !== '');
    }

    public function days(array $f): Collection
    {
        return AttendanceDay::with(['user.department', 'checkIn', 'checkOut'])
            ->whereBetween('work_date', [$f['from'], $f['to'].' 23:59:59'])
            ->when($f['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($f['department_id'] ?? null, fn ($q, $d) => $q->whereHas('user', fn ($u) => $u->where('department_id', $d)))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('day_status', $s))
            ->orderBy('work_date')->orderBy('id')
            ->get()
            ->unique(fn ($d) => $d->user_id.'|'.$d->work_date->toDateString()); // latest row of a date per person
    }

    /**
     * The weekly / monthly report counts for a set of stored days (one person's month, say). Shared with the
     * dashboard's monthly print so both show the same numbers.
     *
     * @return array{attended: int, late: int, absent: int, leave: int, minutes: int}
     */
    public function tally(Collection $days): array
    {
        return [
            'attended' => $days->whereIn('day_status', self::ATTENDED)->count(),
            'late' => $days->where('day_status', 'late')->count(),
            'absent' => $days->where('day_status', 'absent')->count(),
            'leave' => $days->whereIn('day_status', ['on_leave', 'authorized_absence'])->count(),
            'minutes' => (int) $days->sum('total_minutes'),
        ];
    }

    private function hm(?int $minutes): string
    {
        return $minutes === null ? '' : sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function daily(array $f): array
    {
        $days = $this->days($f)->sortBy([['work_date', 'asc'], [fn ($d) => $d->user?->name, 'asc']]);

        return [
            'columns' => ['Date', 'Employee', 'Employee ID', 'Department', 'Check-in', 'Check-out', 'Hours', 'Status'],
            'rows' => $days->map(fn ($d) => [$d->work_date->toDateString(), $d->user?->name, $d->user?->employee_id,
                $d->user?->department?->name, $d->checkIn?->server_time?->format('H:i'), $d->checkOut?->server_time?->format('H:i'),
                $this->hm($d->total_minutes), $d->day_status])->values(),
            'totals' => [
                'Days' => $days->count(),
                'Attended' => $days->whereIn('day_status', self::ATTENDED)->count(),
                'Late' => $days->where('day_status', 'late')->count(),
                'Absent' => $days->where('day_status', 'absent')->count(),
                'Leave / authorised' => $days->whereIn('day_status', ['on_leave', 'authorized_absence'])->count(),
                'Holiday' => $days->where('day_status', 'holiday')->count(),
                'Pending review' => $days->where('day_status', 'pending_review')->count(),
                'Hours' => $this->hm((int) $days->sum('total_minutes')),
            ],
        ];
    }

    private function grouped(array $f, callable $period, string $label): array
    {
        $rows = $this->days($f)
            ->groupBy(fn ($d) => $period($d->work_date).'|'.$d->user_id)
            ->map(function (Collection $g, $key) {
                $u = $g->first()->user;
                $t = $this->tally($g);

                return [explode('|', $key)[0], $u?->name, $u?->department?->name,
                    $t['attended'], $t['late'], $t['absent'], $t['leave'], $this->hm($t['minutes']), $t['minutes']];
            })
            ->sortBy([[0, 'asc'], [1, 'asc']])->values();

        return [
            'columns' => [$label, 'Employee', 'Department', 'Attended', 'Late', 'Absent', 'Leave / authorised', 'Hours'],
            'rows' => $rows->map(fn ($r) => array_slice($r, 0, 8)),
            'totals' => [
                'Attended' => $rows->sum(3), 'Late' => $rows->sum(4), 'Absent' => $rows->sum(5),
                'Leave / authorised' => $rows->sum(6), 'Hours' => $this->hm((int) $rows->sum(8)),
            ],
        ];
    }

    private function late(array $f): array
    {
        $days = $this->days(['status' => 'late'] + $f)->filter(fn ($d) => $d->checkIn);
        $rows = $days->map(function ($d) {
            $start = $this->shiftStart($d);
            $minutes = $this->lateMinutes($d, $start);

            return [$d->work_date->toDateString(), $d->user?->name, $d->user?->department?->name,
                $start?->format('H:i'), $d->checkIn->server_time->format('H:i'), $minutes];
        })->values();

        return [
            'columns' => ['Date', 'Employee', 'Department', 'Scheduled start', 'Check-in', 'Minutes late'],
            'rows' => $rows,
            'totals' => ['Late arrivals' => $rows->count(), 'Total minutes late' => (int) $rows->sum(5),
                'Average minutes late' => $rows->count() ? round($rows->avg(5), 1) : 0],
        ];
    }

    /** Scheduled start of the shift this day belongs to (null without a schedule). */
    public function shiftStart(AttendanceDay $d): ?Carbon
    {
        return $d->user?->schedule($d->work_date)?->shiftOn($d->work_date)['start'];
    }

    /** Minutes between the scheduled start and the check-in (the Late report's definition). */
    public function lateMinutes(AttendanceDay $d, ?Carbon $start = null): ?int
    {
        $start ??= $this->shiftStart($d);

        return $start && $d->checkIn ? max(0, (int) $start->diffInMinutes($d->checkIn->server_time, false)) : null;
    }

    private function absences(array $f): array
    {
        $days = $this->days($f)->whereIn('day_status', self::ABSENT)->values();

        return [
            'columns' => ['Date', 'Employee', 'Department', 'Type', 'Note'],
            'rows' => $days->map(fn ($d) => [$d->work_date->toDateString(), $d->user?->name, $d->user?->department?->name,
                str_replace('_', ' ', $d->day_status), $d->note]),
            'totals' => [
                'Absent' => $days->where('day_status', 'absent')->count(),
                'Authorised absence' => $days->where('day_status', 'authorized_absence')->count(),
                'Leave' => $days->where('day_status', 'on_leave')->count(),
            ],
        ];
    }

    private function hours(array $f): array
    {
        $rows = $this->days($f)->groupBy('user_id')->map(function (Collection $g) {
            $worked = $g->whereNotNull('total_minutes');
            $u = $g->first()->user;

            return [$u?->name, $u?->employee_id, $u?->department?->name, $worked->count(),
                $this->hm((int) $worked->sum('total_minutes')),
                $worked->count() ? $this->hm((int) round($worked->avg('total_minutes'))) : '',
                (int) $worked->sum('total_minutes')];
        })->sortBy(0)->values();

        return [
            'columns' => ['Employee', 'Employee ID', 'Department', 'Days with hours', 'Total hours', 'Average per day'],
            'rows' => $rows->map(fn ($r) => array_slice($r, 0, 6)),
            'totals' => ['Employees' => $rows->count(), 'Days' => $rows->sum(3), 'Total hours' => $this->hm((int) $rows->sum(6))],
        ];
    }

    private function failures(array $f, bool $withScores): array
    {
        $attempts = AttendanceAttempt::with('user.department')
            ->whereBetween('server_time', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
            ->where(fn ($q) => $q->where('final_result', 'like', 'rejected%')->orWhere('final_result', 'like', 'pending%')
                ->orWhere('final_result', 'location_permission_denied'))
            ->when($f['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($f['department_id'] ?? null, fn ($q, $d) => $q->whereHas('user', fn ($u) => $u->where('department_id', $d)))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('final_result', $s))
            ->orderBy('server_time')->get();

        $columns = ['Time', 'Employee', 'Department', 'Type', 'Result', 'GPS', 'Face', 'Liveness'];
        if ($withScores) {
            array_push($columns, 'Distance m', 'Face score', 'Liveness score');
        }

        return [
            'columns' => $columns,
            'rows' => $attempts->map(fn ($a) => array_merge(
                [(string) $a->server_time, $a->user?->name, $a->user?->department?->name, $a->type, $a->final_result,
                    $a->location_result, $a->face_result, $a->liveness_result],
                $withScores ? [$a->distance_m, $a->face_score, $a->liveness_score] : []
            ))->values(),
            'totals' => ['Failures' => $attempts->count()]
                + $attempts->countBy('final_result')->sortKeys()->mapWithKeys(fn ($n, $k) => [str_replace('_', ' ', $k) => $n])->all(),
        ];
    }

    private function describe(array $f): array
    {
        return array_filter([
            'From' => $f['from'] ?? null,
            'To' => $f['to'] ?? null,
            'Department' => isset($f['department_id']) ? Department::find($f['department_id'])?->name : null,
            'Employee' => isset($f['user_id']) ? User::find($f['user_id'])?->name : null,
            'Status' => $f['status'] ?? null,
        ]);
    }
}
