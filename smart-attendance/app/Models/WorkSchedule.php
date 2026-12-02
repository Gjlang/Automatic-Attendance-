<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class WorkSchedule extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'working_days' => 'array',
            'is_default' => 'boolean',
        ];
    }

    /** Shift that starts on $date. Overnight schedules (end <= start) end the next day. */
    public function shiftOn(CarbonInterface $date): array
    {
        $start = Carbon::parse($date->toDateString().' '.$this->start_time);
        $end = Carbon::parse($date->toDateString().' '.$this->end_time);
        if ($end->lte($start)) {
            $end->addDay();
        }

        return ['date' => $start->copy()->startOfDay(), 'start' => $start, 'end' => $end];
    }

    /**
     * The shift a scan at $at belongs to: the one (yesterday, today or tomorrow) whose window is closest.
     * So 00:30 belongs to yesterday's 22:00-06:00 shift, and 07:00 to today's 09:00-18:00 shift.
     */
    public function shiftFor(CarbonInterface $at): array
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;

        foreach ([-1, 0, 1] as $offset) {
            $shift = $this->shiftOn($at->copy()->startOfDay()->addDays($offset));
            $distance = match (true) {
                $at->lt($shift['start']) => $shift['start']->getTimestamp() - $at->getTimestamp(),
                $at->gt($shift['end']) => $at->getTimestamp() - $shift['end']->getTimestamp(),
                default => 0,
            };
            if ($distance <= $bestDistance) { // ties go to the later shift
                [$best, $bestDistance] = [$shift, $distance];
            }
        }

        return $best;
    }

    public function isWorkingDay(CarbonInterface $date): bool
    {
        return in_array($date->isoWeekday(), array_map('intval', $this->working_days ?? [1, 2, 3, 4, 5]), true);
    }
}
