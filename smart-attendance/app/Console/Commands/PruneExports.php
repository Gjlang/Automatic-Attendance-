<?php

namespace App\Console\Commands;

use App\Services\ExportService;
use Illuminate\Console\Command;

class PruneExports extends Command
{
    protected $signature = 'exports:prune';

    protected $description = 'Delete export files whose download link expired.';

    public function handle(ExportService $exports): int
    {
        $this->info('Expired exports removed: '.$exports->prune());

        return self::SUCCESS;
    }
}
