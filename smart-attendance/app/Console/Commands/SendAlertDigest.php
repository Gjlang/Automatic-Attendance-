<?php

namespace App\Console\Commands;

use App\Services\AttendanceAlertService;
use Illuminate\Console\Command;

class SendAlertDigest extends Command
{
    protected $signature = 'attendance:alert-digest';

    protected $description = 'Send HR the daily digest of scans waiting for review (only in daily_digest mode).';

    public function handle(AttendanceAlertService $alerts): int
    {
        $this->info('Scans listed in the digest: '.$alerts->digest());

        return self::SUCCESS;
    }
}
