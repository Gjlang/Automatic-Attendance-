<?php

use Illuminate\Support\Facades\Schedule;

// 23:59 closes day shifts; 04:00 closes shifts that ran past midnight. Idempotent, so overlap is safe.
Schedule::command('attendance:close-day')->dailyAt('23:59')->withoutOverlapping();
Schedule::command('attendance:close-day')->dailyAt('04:00')->withoutOverlapping();
Schedule::command('exports:prune')->hourly();
Schedule::command('privacy:purge')->dailyAt('02:30')->withoutOverlapping();
Schedule::command('attendance:check-services')->everyFiveMinutes();
