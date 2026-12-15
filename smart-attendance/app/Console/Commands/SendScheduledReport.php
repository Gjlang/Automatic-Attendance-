<?php

namespace App\Console\Commands;

use App\Services\ScheduledReportService;
use Illuminate\Console\Command;

/** Shared body of reports:weekly-leave and reports:daily-attendance. */
abstract class SendScheduledReport extends Command
{
    protected string $type;

    public function handle(ScheduledReportService $reports): int
    {
        $result = $reports->run($this->type, (bool) $this->option('force'), (bool) $this->option('dry-run'));

        if ($result['status'] === 'dry-run' && $result['content']) {
            $c = $result['content'];
            unset($c['attachment']);
            if (isset($c['filename'])) {
                $c['filename'] .= ' ('.round(strlen(base64_decode($result['content']['attachment'])) / 1024).' KB, not saved)';
            }
            $this->line(json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        $line = '['.now()->format('Y-m-d H:i').'] '.$this->name.': '.$result['message'].($result['status'] === 'dry-run' ? ' Dry run: nothing sent or recorded.' : '');
        $result['status'] === 'failed' ? $this->error($line) : $this->info($line);

        return $result['status'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
