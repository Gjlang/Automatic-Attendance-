<?php

namespace App\Services;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Data for /admin/employees/{id}/attendance. Raw evidence is only loaded when the viewer may see it. */
class EmployeeProfileService
{
    public function __construct(private AttendanceService $attendance) {}

    public function build(User $user, bool $withDetails): array
    {
        $year = AttendanceDay::with(['checkIn', 'checkOut'])
            ->where('user_id', $user->id)
            ->where('work_date', '>=', today()->subDays(365)->toDateString())
            ->orderByDesc('work_date')->orderByDesc('id')
            ->get()
            ->unique(fn ($d) => $d->work_date->toDateString());

        return [
            'schedule' => $user->schedule(today()),
            'devices' => $user->trustedDevices()->latest('last_seen_at')->get(),
            'daily' => $year->filter(fn ($d) => $d->work_date->gte(today()->subDays(30)))->values(),
            'weekly' => $this->group($year, fn (Carbon $d) => $d->copy()->startOfWeek()->toDateString(), 12),
            'monthly' => $this->group($year, fn (Carbon $d) => $d->format('Y-m'), 12),
            'lateTrend' => $this->lateTrend($year),
            'month' => $this->attendance->monthSummary($user, today()),
            'leaves' => $user->leaves()->latest('start_date')->limit(20)->get(),
            'absences' => $year->where('day_status', 'absent')->take(20)->values(),
            'attempts' => $withDetails
                ? AttendanceAttempt::with(['gpsReadings', 'faceVerifications', 'livenessChecks'])
                    ->where('user_id', $user->id)->latest('id')->limit(20)->get()
                : collect(),
        ];
    }

    /** Totals per period (week start date or Y-m), newest first. */
    private function group(Collection $days, callable $key, int $limit): Collection
    {
        return $days->groupBy(fn ($d) => $key($d->work_date))
            ->map(fn ($g, $period) => [
                'period' => $period,
                'present' => $g->whereIn('day_status', ['present', 'late', 'missing_checkout'])->count(),
                'late' => $g->where('day_status', 'late')->count(),
                'absent' => $g->where('day_status', 'absent')->count(),
                'on_leave' => $g->where('day_status', 'on_leave')->count(),
                'minutes' => (int) $g->sum('total_minutes'),
            ])
            ->sortKeysDesc()->take($limit)->values();
    }

    /** Late arrivals per week for the last 12 weeks (oldest first, for the chart). */
    private function lateTrend(Collection $days): Collection
    {
        return collect(range(11, 0))->map(function ($ago) use ($days) {
            $start = today()->startOfWeek()->subWeeks($ago);

            return [
                'label' => $start->format('d M'),
                'value' => $days->filter(fn ($d) => $d->day_status === 'late'
                    && $d->work_date->between($start, $start->copy()->endOfWeek()))->count(),
            ];
        });
    }
}
