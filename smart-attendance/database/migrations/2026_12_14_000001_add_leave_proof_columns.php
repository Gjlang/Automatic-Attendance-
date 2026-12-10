<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Leave proof + decision details. Additive only (plain ALTER TABLE ADD COLUMN for SQLite 3.7); old rows keep NULLs.
 * Adds the "Emergency" leave type only when HR already manages types (an empty table means the built-ins, which now
 * include it, are used).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table "leaves" add column "attachments" text null');      // JSON list: path, name, mime, size
        DB::statement('alter table "leaves" add column "decided_at" datetime null');
        DB::statement('alter table "leaves" add column "decision_reason" text null');

        if (DB::table('leave_types')->exists() && ! DB::table('leave_types')->where('key', 'emergency')->exists()) {
            DB::table('leave_types')->insert(['key' => 'emergency', 'name' => 'Emergency', 'active' => true,
                'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Additive-only policy: never drop on the live server. (Old SQLite cannot drop a column anyway.)
    }
};
