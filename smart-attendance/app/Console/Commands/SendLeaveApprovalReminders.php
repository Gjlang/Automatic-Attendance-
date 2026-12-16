<?php

namespace App\Console\Commands;

use App\Services\LeaveApprovalService;
use Illuminate\Console\Command;

/** cPanel cron, every hour: a HOD / manager who has not decided 24 hours after the email gets it once more (new link). */
class SendLeaveApprovalReminders extends Command
{
    protected $signature = 'leaves:approval-reminders';

    protected $description = 'Resend the HOD / MANAGEMENT APPROVAL email once to approvers who have not decided after 24 hours';

    public function handle(LeaveApprovalService $approvals): int
    {
        $sent = $approvals->remind();
        $this->info('['.now()->format('Y-m-d H:i')."] leaves:approval-reminders: {$sent} reminder(s) queued.");

        return self::SUCCESS;
    }
}
