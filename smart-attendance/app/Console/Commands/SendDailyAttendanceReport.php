<?php

namespace App\Console\Commands;

class SendDailyAttendanceReport extends SendScheduledReport
{
    protected $signature = 'reports:daily-attendance
        {--dry-run : Show what would be sent; send and record nothing}
        {--force : Send again even if today\'s email was already sent}';

    protected $description = 'Email the attendance Excel and who has checked in (cron: Mon-Fri 09:10; skips public holidays)';

    protected string $type = 'daily_attendance';
}
