<?php

namespace App\Console\Commands;

use App\Services\LoanService;
use Illuminate\Console\Command;

class SendLoanReminders extends Command
{
    protected $signature = 'loans:remind {--dry-run : List the reminders that would go out today; send and change nothing}';

    protected $description = 'Send due-soon, due-today and overdue loan reminders, then the overdue digest to approvers';

    public function handle(LoanService $loans): int
    {
        $dryRun = (bool) $this->option('dry-run');
        [$sent, $digest, $plan] = $loans->sendReminders($dryRun);

        if (! $dryRun) {
            $this->info("Reminders sent: {$sent}. Items in overdue digest: {$digest}.");

            return self::SUCCESS;
        }

        $this->table(['Reminder', 'Asset', 'Borrower', 'Due'], array_map(fn ($p) => [
            $p['kind'], $p['loan']->asset->code, $p['loan']->user->name, $p['loan']->expected_return->format('d M Y'),
        ], $plan));
        $this->info("Dry run: {$sent} reminder(s) would be sent. Items in overdue digest: {$digest}. Nothing was sent or changed.");

        return self::SUCCESS;
    }
}
