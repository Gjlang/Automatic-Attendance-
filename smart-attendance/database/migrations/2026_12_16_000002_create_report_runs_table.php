<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R14 scheduled report log: one row per report per day. The unique index makes a second cron run of the same day
 * a no-op (sent once), and Admin > Leave > Reports reads last run / status from it. Plain SQL for SQLite 3.7.17.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create table if not exists "report_runs" ("id" integer primary key autoincrement not null, '
            .'"report_type" varchar not null, "run_date" date not null, "status" varchar not null, '
            .'"recipients" text null, "detail" text null, "sent_at" datetime null, '
            .'"created_at" datetime null, "updated_at" datetime null)');
        DB::statement('create unique index if not exists "report_runs_report_type_run_date_unique" on "report_runs" ("report_type", "run_date")');
    }

    public function down(): void
    {
        // Additive-only policy: never drop on the live server.
    }
};
