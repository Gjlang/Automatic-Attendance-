<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R14 leave board: annual leave entitlement and carry-forward per employee per year, plus each employee's join date
 * and company (the board's "Join Date" line and BIMSB / BMMSB / BPMSB groups). Additive only, plain SQL that
 * SQLite 3.7.17 runs. users.annual_leave_days (the R12 field) stays in use for the current year.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create table if not exists "leave_entitlements" ("id" integer primary key autoincrement not null, '
            .'"user_id" integer not null references "users"("id") on delete cascade, "year" integer not null, '
            .'"eligible" tinyint(1) not null default \'1\', "entitled_days" integer null, '
            .'"carried_forward_days" integer not null default \'0\', "note" varchar null, "updated_by" integer null, '
            .'"created_at" datetime null, "updated_at" datetime null)');
        DB::statement('create unique index if not exists "leave_entitlements_user_id_year_unique" on "leave_entitlements" ("user_id", "year")');
        DB::statement('alter table "users" add column "join_date" date null');
        DB::statement('alter table "users" add column "company" varchar null');
        // No rows are copied in: without a row, the board reads users.annual_leave_days for the current year and the
        // owners' "not eligible" default (config) applies. A row appears when HR saves the board. No live data changes.
    }

    public function down(): void
    {
        // Additive-only policy: never drop on the live server.
    }
};
