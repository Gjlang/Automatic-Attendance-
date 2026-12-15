<?php

use Illuminate\Support\Facades\Schedule;

// 23:59 closes day shifts; 04:00 closes shifts that ran past midnight. Idempotent, so overlap is safe.
Schedule::command('attendance:close-day')->dailyAt('23:59')->withoutOverlapping();
Schedule::command('attendance:close-day')->dailyAt('04:00')->withoutOverlapping();
Schedule::command('exports:prune')->hourly();
Schedule::command('privacy:purge')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('attendance:check-services')->everyFiveMinutes();

// cPanel / shared hosting has no long-running queue worker: the per-minute cron (schedule:run) works the queue.
// On a VPS with Supervisor running queue:work this is harmless (the queue is simply empty).
// 3 tries, a minute apart: one mail-server hiccup does not lose an email.
Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3 --backoff=60')->everyMinute()->withoutOverlapping();

// Asset loan reminders + approver overdue digest. One reminder per loan per day (loans.last_reminder_at).
Schedule::command('loans:remind')->dailyAt('09:00')->timezone(config('app.timezone'))->withoutOverlapping();

// Report emails (Admin > Leave > Reports). The server runs them from their own cPanel cron lines; report_runs
// makes a second firing on the same day a no-op, so both being active is safe.
Schedule::command('reports:weekly-leave')->weeklyOn(1, '09:00')->withoutOverlapping();
Schedule::command('reports:daily-attendance')->weekdays()->at('09:10')->withoutOverlapping();

// HR digest of scans waiting for review. Does nothing unless notifications are on and in daily_digest mode.
Schedule::command('attendance:alert-digest')->dailyAt(config('attendance.notifications.digest_at'))->withoutOverlapping();
