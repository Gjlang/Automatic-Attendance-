<?php

namespace App\Jobs;

use App\Models\Export;
use App\Services\ExportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Builds one export file in the background (chunked queries), then marks it ready. */
class RunExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $exportId) {}

    public function handle(ExportService $exports): void
    {
        $export = Export::with('requester')->find($this->exportId);
        if ($export && $export->status === 'queued') {
            $exports->build($export);
        }
    }
}
