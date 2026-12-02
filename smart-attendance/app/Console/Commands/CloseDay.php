<?php

namespace App\Console\Commands;

use App\Services\CloseDayService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class CloseDay extends Command
{
    protected $signature = 'attendance:close-day {--date= : Work date to close (Y-m-d). Default: yesterday and today}';

    protected $description = 'Mark absences, holidays, leave, pending reviews and missing check-outs. Safe to run repeatedly.';

    public function handle(CloseDayService $service): int
    {
        // Default covers both dates so a night shift that ends after midnight is closed by the next run.
        $dates = $this->option('date')
            ? [Carbon::createFromFormat('Y-m-d', $this->option('date'))]
            : [today()->subDay(), today()];

        foreach ($dates as $date) {
            $counts = $service->close($date);
            $this->info($date->toDateString().': '.collect($counts)->map(fn ($n, $k) => "$k=$n")->join(', '));
        }

        return self::SUCCESS;
    }
}
