<?php

namespace App\Console\Commands;

class SendWeeklyLeaveReport extends SendScheduledReport
{
    protected $signature = 'reports:weekly-leave
        {--dry-run : Show what would be sent; send and record nothing}
        {--force : Send again even if this week\'s email was already sent today}';

    protected $description = 'Email the weekly leave monitor (cron: Monday 09:00)';

    protected string $type = 'weekly_leave';
}
