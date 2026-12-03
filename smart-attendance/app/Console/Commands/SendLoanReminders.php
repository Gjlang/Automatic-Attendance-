<?php

namespace App\Console\Commands;

use App\Services\LoanService;
use Illuminate\Console\Command;

class SendLoanReminders extends Command
{
    protected $signature = 'loans:remind';

    protected $description = 'Send due-tomorrow, due-today and overdue loan reminders, then the overdue digest to approvers';

    public function handle(LoanService $loans): int
    {
        [$sent, $digest] = $loans->sendReminders();
        $this->info("Reminders sent: {$sent}. Items in overdue digest: {$digest}.");

        return self::SUCCESS;
    }
}
