<?php

namespace App\Support;

use App\Models\EmployeeSchedule;
use App\Models\Holiday;
use App\Models\User;
use App\Models\WorkSchedule;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Working days of leave for many people at once, with a fixed number of queries (holidays, schedule history and the
 * default schedule loaded up front). Same rule as LeaveService::workingDays: the schedule in force on the leave's
 * first day decides the working weekdays; public / company holidays (whole company or the person's department) are
 * left out.
 */
class WorkingDays
{
    /** @var array<string, list<?int>> date => department ids (null = whole company) */
    private array $holidays;

    private Collection $history;

    private ?WorkSchedule $default;

    public function __construct(Collection $users, CarbonInterface $from, CarbonInterface $to)
    {
        $this->holidays = Holiday::whereBetween('date', [$from->toDateString(), $to->toDateString().' 23:59:59'])->get()
            ->groupBy(fn ($h) => $h->date->toDateString())->map(fn ($g) => $g->pluck('department_id')->all())->all();
        $this->history = EmployeeSchedule::with('workSchedule')->whereIn('user_id', $users->pluck('id'))->get()->groupBy('user_id');
        $this->default = WorkSchedule::where('is_default', true)->first();
        (new \Illuminate\Database\Eloquent\Collection($users->all()))->loadMissing('workSchedule');
    }

    /** @return list<string> the working dates (Y-m-d) of $user from $from to $to, schedule as on $scheduleAt */
    public function dates(User $user, CarbonInterface $from, CarbonInterface $to, CarbonInterface $scheduleAt): array
    {
        $schedule = $this->scheduleOn($user, Carbon::parse($scheduleAt->toDateString()));
        $dates = [];
        for ($d = Carbon::parse($from->toDateString()); $d->lte($to); $d->addDay()) {
            $working = $schedule ? $schedule->isWorkingDay($d) : $d->isWeekday();
            if ($working && ! $this->isHoliday($user, $d->toDateString())) {
                $dates[] = $d->toDateString();
            }
        }

        return $dates;
    }

    public function isHoliday(User $user, string $date): bool
    {
        foreach ($this->holidays[$date] ?? [] as $department) {
            if ($department === null || (int) $department === (int) $user->department_id) {
                return true;
            }
        }

        return false;
    }

    /** A whole-company holiday (public holiday / company closed day) on this date. */
    public static function companyHoliday(CarbonInterface $date): bool
    {
        return Holiday::whereDate('date', $date->toDateString())->whereNull('department_id')->exists();
    }

    private function scheduleOn(User $user, Carbon $date): ?WorkSchedule
    {
        $period = $this->history->get($user->id)?->filter(fn ($p) => $p->effective_from->lte($date) && (! $p->effective_to || $p->effective_to->gte($date)))
            ->sortByDesc('effective_from')->first();

        return $period?->workSchedule ?? $user->workSchedule ?? $this->default;
    }
}
