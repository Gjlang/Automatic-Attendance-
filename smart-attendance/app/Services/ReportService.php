<?php

namespace App\Services;


use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\Department;
use App\Models\User;
use App\Support\UnpaidLeave;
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

    /**
     * The whole report in memory (screen, PDF). Rows are a Collection, totals an array.
     *
     * @param  array{from?:string,to?:string,department_id?:int,user_id?:int,status?:string}  $f
     */
    public function run(string $type, array $f, bool $withScores = false): array
    {
        $report = $this->stream($type, $f, $withScores);
        $report['rows'] = collect(iterator_to_array($report['rows'], false));
        $report['totals'] = ($report['totals'])();

        return $report;
    }

    /**
     * The same report for exports: attendance days are read in chunks and rows come out of a generator, so memory
     * stays flat for row-per-day reports (grouped reports keep one row per employee/period). 'totals' is a closure,
     * valid once every row has been read.
     */
    public function stream(string $type, array $f, bool $withScores = false): array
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

    /** Number of rows the report has, counted without keeping them; stops counting past $limit. */
    public function countRows(string $type, array $f, bool $withScores, int $limit): int
    {
        $n = 0;
        foreach ($this->stream($type, $f, $withScores)['rows'] as $row) {
            if (++$n > $limit) {
                break;
            }
        }

        return $n;
    }

    public function normalise(array $f): array
    {
        $f['from'] = ! empty($f['from']) ? $f['from'] : today()->startOfMonth()->toDateString();
        $f['to'] = ! empty($f['to']) ? $f['to'] : today()->toDateString();

        return array_filter($f, fn ($v) => $v !== null && $v !== '');
    }

    /** Stored days of the filter (first row per person and date), for the dashboard grid / month print and payroll. */
    public function days(array $f): Collection
    {
        return collect($this->dayGroups($f))->flatten(1);
    }

    /**
     * Attendance days of the filter, one date at a time, read 500 rows per query. Per person and date the first row
     * (lowest id) counts, as before.
     *
     * @return \Generator<int, list<AttendanceDay>>
     */
    private function dayGroups(array $f): \Generator
    {
        $query = AttendanceDay::with(['user.department', 'checkIn', 'checkOut'])
            ->whereBetween('work_date', [$f['from'], $f['to'].' 23:59:59'])
            ->when($f['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($f['department_id'] ?? null, fn ($q, $d) => $q->whereHas('user', fn ($u) => $u->where('department_id', $d)))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('day_status', $s))
            ->orderBy('work_date')->orderBy('id'); // unique order: chunks never skip or repeat a row

        $date = null;
        $group = [];
        foreach ($query->lazy(500) as $day) {
            $key = $day->work_date->toDateString();
            if ($key !== $date && $group !== []) {
                yield array_values($group);
                $group = [];
            }
            $date = $key;
            $group[$day->user_id] ??= $day;
        }
        if ($group !== []) {
            yield array_values($group);
        }
    }

    /**
     * The weekly / monthly report counts for a set of stored days (one person's month, say). Shared with the
     * dashboard's monthly print so both show the same numbers.
     *
     * @return array{attended: int, late: int, absent: int, leave: int, minutes: int}
     */
    public function tally(Collection $days): array
    {
        $s = $days->map(fn ($d) => UnpaidLeave::status($d));

        return [
            'attended' => $s->filter(fn ($v) => in_array($v, self::ATTENDED, true))->count(),
            'late' => $s->filter(fn ($v) => $v === 'late')->count(),
            'absent' => $s->filter(fn ($v) => $v === 'absent')->count(),
            'leave' => $s->filter(fn ($v) => in_array($v, ['on_leave', 'authorized_absence'], true))->count(),
            'minutes' => (int) $days->sum('total_minutes'),
        ];
    }

    private function hm(?int $minutes): string
    {
        return $minutes === null ? '' : sprintf('%d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    private function daily(array $f): array
    {
        $t = ['Days' => 0, 'Attended' => 0, 'Late' => 0, 'Unpaid (no check-in / check-out)' => 0, 'Leave / authorised' => 0, 'Holiday' => 0, 'Pending review' => 0];
        $minutes = 0;

        $rows = (function () use ($f, &$t, &$minutes) {
            foreach ($this->dayGroups($f) as $days) {
                usort($days, fn ($a, $b) => $a->user?->name <=> $b->user?->name);
                foreach ($days as $d) {
                    $s = UnpaidLeave::status($d);
                    $t['Days']++;
                    $t['Attended'] += (int) in_array($s, self::ATTENDED, true);
                    $t['Late'] += (int) ($s === 'late');
                    $t['Unpaid (no check-in / check-out)'] += (int) ($s === 'absent');
                    $t['Leave / authorised'] += (int) in_array($s, ['on_leave', 'authorized_absence'], true);
                    $t['Holiday'] += (int) ($s === 'holiday');
                    $t['Pending review'] += (int) ($s === 'pending_review');
                    $minutes += (int) $d->total_minutes;

                    yield [$d->work_date->toDateString(), $d->user?->name, $d->user?->employee_id,
                        $d->user?->department?->name, $d->checkIn?->server_time?->format('H:i'), $d->checkOut?->server_time?->format('H:i'),
                        $this->hm($d->total_minutes), $s];
                }
            }
        })();

        return [
            'columns' => ['Date', 'Employee', 'Employee ID', 'Department', 'Check-in', 'Check-out', 'Hours', 'Status'],
            'rows' => $rows,
            'totals' => function () use (&$t, &$minutes) {
                return $t + ['Hours' => $this->hm($minutes)];
            },
        ];
    }

    private function grouped(array $f, callable $period, string $label): array
    {
        $sums = [0, 0, 0, 0, 0]; // attended, late, absent, leave, minutes

        $rows = (function () use ($f, $period, &$sums) {
            $acc = [];
            foreach ($this->dayGroups($f) as $days) {
                foreach ($days as $d) {
                    $key = $period($d->work_date).'|'.$d->user_id;
                    $acc[$key] ??= [$period($d->work_date), $d->user?->name, $d->user?->department?->name, 0, 0, 0, 0, 0];
                    $s = UnpaidLeave::status($d);
                    $acc[$key][3] += (int) in_array($s, self::ATTENDED, true);
                    $acc[$key][4] += (int) ($s === 'late');
                    $acc[$key][5] += (int) ($s === 'absent');
                    $acc[$key][6] += (int) in_array($s, ['on_leave', 'authorized_absence'], true);
                    $acc[$key][7] += (int) $d->total_minutes;
                }
            }
            usort($acc, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

            foreach ($acc as $r) {
                foreach ([3, 4, 5, 6, 7] as $i => $col) {
                    $sums[$i] += $r[$col];
                }
                yield [$r[0], $r[1], $r[2], $r[3], $r[4], $r[5], $r[6], $this->hm($r[7])];
            }
        })();

        return [
            'columns' => [$label, 'Employee', 'Department', 'Attended', 'Late', 'Unpaid (no check-in / check-out)', 'Leave / authorised', 'Hours'],
            'rows' => $rows,
            'totals' => function () use (&$sums) {
                return ['Attended' => $sums[0], 'Late' => $sums[1], 'Unpaid (no check-in / check-out)' => $sums[2],
                    'Leave / authorised' => $sums[3], 'Hours' => $this->hm($sums[4])];
            },
        ];
    }

    private function late(array $f): array
    {
        $count = $total = $measured = 0;

        $rows = (function () use ($f, &$count, &$total, &$measured) {
            foreach ($this->dayGroups(['status' => 'late'] + $f) as $days) {
                foreach ($days as $d) {
                    if (! $d->checkIn) {
                        continue;
                    }
                    $start = $this->shiftStart($d);
                    $minutes = $this->lateMinutes($d, $start);
                    $count++;
                    $total += (int) $minutes;
                    $measured += (int) ($minutes !== null);

                    yield [$d->work_date->toDateString(), $d->user?->name, $d->user?->department?->name,
                        $start?->format('H:i'), $d->checkIn->server_time->format('H:i'), $minutes];
                }
            }
        })();

        return [
            'columns' => ['Date', 'Employee', 'Department', 'Scheduled start', 'Check-in', 'Minutes late'],
            'rows' => $rows,
            'totals' => function () use (&$count, &$total, &$measured) {
                return ['Late arrivals' => $count, 'Total minutes late' => $total,
                    'Average minutes late' => $measured ? round($total / $measured, 1) : 0];
            },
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
        $t = ['Unpaid (no check-in / check-out)' => 0, 'Authorised absence' => 0, 'Leave' => 0];
        $label = ['absent' => 'Unpaid (no check-in / check-out)', 'authorized_absence' => 'Authorised absence', 'on_leave' => 'Leave'];

        $rows = (function () use ($f, &$t, $label) {
            foreach ($this->dayGroups($f) as $days) {
                foreach ($days as $d) {
                    $s = UnpaidLeave::status($d);
                    if (! in_array($s, self::ABSENT, true)) {
                        continue;
                    }
                    $t[$label[$s]]++;

                    yield [$d->work_date->toDateString(), $d->user?->name, $d->user?->department?->name,
                        $label[$s], $d->note];
                }
            }
        })();

        return [
            'columns' => ['Date', 'Employee', 'Department', 'Type', 'Note'],
            'rows' => $rows,
            'totals' => function () use (&$t) {
                return $t;
            },
        ];
    }

    private function hours(array $f): array
    {
        $employees = $daysWorked = $minutes = 0;

        $rows = (function () use ($f, &$employees, &$daysWorked, &$minutes) {
            $acc = [];
            foreach ($this->dayGroups($f) as $days) {
                foreach ($days as $d) {
                    $acc[$d->user_id] ??= [$d->user?->name, $d->user?->employee_id, $d->user?->department?->name, 0, 0];
                    if ($d->total_minutes !== null) {
                        $acc[$d->user_id][3]++;
                        $acc[$d->user_id][4] += (int) $d->total_minutes;
                    }
                }
            }
            usort($acc, fn ($a, $b) => $a[0] <=> $b[0]);

            foreach ($acc as $r) {
                $employees++;
                $daysWorked += $r[3];
                $minutes += $r[4];
                yield [$r[0], $r[1], $r[2], $r[3], $this->hm($r[4]), $r[3] ? $this->hm((int) round($r[4] / $r[3])) : ''];
            }
        })();

        return [
            'columns' => ['Employee', 'Employee ID', 'Department', 'Days with hours', 'Total hours', 'Average per day'],
            'rows' => $rows,
            'totals' => function () use (&$employees, &$daysWorked, &$minutes) {
                return ['Employees' => $employees, 'Days' => $daysWorked, 'Total hours' => $this->hm($minutes)];
            },
        ];
    }

    private function failures(array $f, bool $withScores): array
    {
        $columns = ['Time', 'Employee', 'Department', 'Type', 'Result', 'GPS', 'Face', 'Liveness'];
        if ($withScores) {
            array_push($columns, 'Distance m', 'Face score', 'Liveness score');
        }
        $byResult = [];

        $rows = (function () use ($f, $withScores, &$byResult) {
            $attempts = AttendanceAttempt::with('user.department')
                ->whereBetween('server_time', [$f['from'].' 00:00:00', $f['to'].' 23:59:59'])
                ->where(fn ($q) => $q->where('final_result', 'like', 'rejected%')->orWhere('final_result', 'like', 'pending%')
                    ->orWhere('final_result', 'location_permission_denied'))
                ->when($f['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
                ->when($f['department_id'] ?? null, fn ($q, $d) => $q->whereHas('user', fn ($u) => $u->where('department_id', $d)))
                ->when($f['status'] ?? null, fn ($q, $s) => $q->where('final_result', $s))
                ->orderBy('server_time')->orderBy('id');

            foreach ($attempts->lazy(500) as $a) {
                $byResult[$a->final_result] = ($byResult[$a->final_result] ?? 0) + 1;

                yield array_merge(
                    [(string) $a->server_time, $a->user?->name, $a->user?->department?->name, $a->type, $a->final_result,
                        $a->location_result, $a->face_result, $a->liveness_result],
                    $withScores ? [$a->distance_m, $a->face_score, $a->liveness_score] : []
                );
            }
        })();

        return [
            'columns' => $columns,
            'rows' => $rows,
            'totals' => function () use (&$byResult) {
                ksort($byResult);

                return ['Failures' => array_sum($byResult)]
                    + collect($byResult)->mapWithKeys(fn ($n, $k) => [str_replace('_', ' ', $k) => $n])->all();
            },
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
