<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The paper leave form, online: company, key holder, working days applied, both signatures, and each employee's
 * annual leave entitlement. Additive only (plain ALTER TABLE ADD COLUMN for SQLite 3.7); old rows keep NULLs.
 * Adds the form's two unpaid types only when HR already manages types (an empty table means the built-ins are used).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table "leaves" add column "company" varchar null');
        DB::statement('alter table "leaves" add column "key_holder_id" integer null');
        DB::statement('alter table "leaves" add column "days" integer null');
        DB::statement('alter table "leaves" add column "applicant_signature" varchar null'); // private-disk path (PNG)
        DB::statement('alter table "leaves" add column "approver_signature" varchar null');
        DB::statement('alter table "users" add column "annual_leave_days" integer null');

        if (DB::table('leave_types')->exists()) {
            foreach (['medical_unpaid' => 'Medical Leave (Unpaid)', 'emergency_unpaid' => 'Emergency Leave (Unpaid)'] as $key => $name) {
                if (! DB::table('leave_types')->where('key', $key)->exists()) {
                    DB::table('leave_types')->insert(['key' => $key, 'name' => $name, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    public function down(): void
    {
        // Additive-only policy: never drop on the live server. (Old SQLite cannot drop a column anyway.)
    }
};
