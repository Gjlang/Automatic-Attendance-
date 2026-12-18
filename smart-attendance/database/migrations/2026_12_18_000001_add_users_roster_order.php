<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R23: HR's own row order on the leave roster (moved with the up / down arrows, inside each company group).
 * Additive only (plain ALTER TABLE ADD COLUMN for SQLite 3.7); NULL = not ordered yet (A-Z after the ordered ones).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table "users" add column "roster_order" integer null');
    }

    public function down(): void
    {
        // Additive-only policy: never drop on the live server. (Old SQLite cannot drop a column anyway.)
    }
};
