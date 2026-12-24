<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R27 kiosk check-in: one row per paired kiosk device (the device's cookie is stored only as a SHA-256 hash), and on
 * each scan attempt the kiosk it came from and how far ahead of the second-best face the match was. Additive only,
 * plain SQL that SQLite 3.7.17 runs. No existing row changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create table if not exists "kiosks" ("id" integer primary key autoincrement not null, '
            .'"name" varchar not null, "token_hash" varchar not null, "allowed_ips" text null, '
            .'"active" tinyint(1) not null default \'1\', "paired_by" integer null references "users"("id") on delete set null, '
            .'"revoked_at" datetime null, "last_seen_at" datetime null, "created_at" datetime null, "updated_at" datetime null)');
        DB::statement('create unique index if not exists "kiosks_token_hash_unique" on "kiosks" ("token_hash")');
        DB::statement('alter table "attendance_attempts" add column "kiosk_id" integer null');
        DB::statement('alter table "attendance_attempts" add column "match_margin" numeric null');
        DB::statement('create index if not exists "attendance_attempts_kiosk_id_index" on "attendance_attempts" ("kiosk_id")');
    }

    public function down(): void
    {
        // Additive-only policy: never drop on the live server.
    }
};
