<?php

namespace App\Console\Commands;

use App\Services\CloseDayService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class CloseDay extends Command
{
    protected $signature = 'attendance:close-day
        {--date= : Work date to close (Y-m-d). Default: yesterday and today}
        {--dry-run : Show what would be written, change nothing}';

    protected $description = 'Mark absences, holidays, leave, pending reviews and missing check-outs. Safe to run repeatedly.';

    public function handle(CloseDayService $service): int
    {
        // Default covers both dates so a night shift that ends after midnight is closed by the next run.
        $dates = $this->option('date')
            ? [Carbon::createFromFormat('Y-m-d', $this->option('date'))]
            : [today()->subDay(), today()];

        foreach ($dates as $date) {
            if ($this->option('dry-run')) {
                $this->preview($service, $date);

                continue;
            }

            $counts = $service->close($date);
            $this->info($date->toDateString().': '.$this->summary($counts));
        }

        return self::SUCCESS;
    }

    private function preview(CloseDayService $service, Carbon $date): void
    {
        $plan = $service->preview($date);
        $this->info('[dry run] '.$date->toDateString().' would write: '.$this->summary($plan['counts']));

        $id = fn ($user) => $user?->employee_id ?: 'user #'.$user?->id; // employee ID only, never names
        $rows = collect($plan['rows'])->map(fn ($r) => [$id($r['user']), $date->toDateString(), $r['day_status']])
            ->merge($plan['missing_checkout']->map(fn ($d) => [$id($d->user), $d->work_date->toDateString(), 'open -> missing_checkout']));

        if ($rows->isNotEmpty()) {
            $this->table(['Employee ID', 'Work date', 'Would become'], $rows->all());
        }
    }

    private function summary(array $counts): string
    {
        return collect($counts)->map(fn ($n, $k) => "$k=$n")->join(', ');
    }
}
