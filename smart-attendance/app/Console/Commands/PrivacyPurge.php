<?php

namespace App\Console\Commands;

use App\Services\RetentionService;
use Illuminate\Console\Command;

class PrivacyPurge extends Command
{
    protected $signature = 'privacy:purge {--dry-run : Only show what would be deleted}';

    protected $description = 'Delete or anonymise personal data past its retention period (legal holds and pending reviews are kept).';

    public function handle(RetentionService $retention): int
    {
        $dry = (bool) $this->option('dry-run');
        $counts = $retention->purge($dry);

        $this->table(['Data', $dry ? 'Would purge' : 'Purged'], collect($counts)->map(fn ($n, $k) => [str_replace('_', ' ', $k), $n])->values());
        $this->info($dry ? 'Dry run: nothing was changed.' : 'Done. Summary written to the audit log.');

        return self::SUCCESS;
    }
}
