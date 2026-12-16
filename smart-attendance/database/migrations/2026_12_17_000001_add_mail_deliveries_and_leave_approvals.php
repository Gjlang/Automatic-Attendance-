<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R15, additive only (plain SQL for SQLite 3.7.17):
 *  - mail_deliveries: one row per email per recipient (report emails, leave approval emails): queued / sent /
 *    retrying / failed with the SMTP error text. Shown as the "Delivery log" on Admin > Leave > Reports.
 *  - leave_approval_tokens: the no-login "Review and sign" links (HOD, then Management). Only a SHA-256 hash of the
 *    link's random token is stored; one open link per approver per step.
 *  - leaves: who decided each step, when, the drawn signature (private-disk path) and the comment.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create table if not exists "mail_deliveries" ("id" integer primary key autoincrement not null, '
            .'"kind" varchar not null, "ref_id" integer null, "email" varchar not null, "subject" varchar null, '
            .'"status" varchar not null, "error" text null, "attempts" integer not null default 0, "note" varchar null, '
            .'"sent_at" datetime null, "created_at" datetime null, "updated_at" datetime null)');
        DB::statement('create index if not exists "mail_deliveries_kind_ref_id_index" on "mail_deliveries" ("kind", "ref_id")');

        DB::statement('create table if not exists "leave_approval_tokens" ("id" integer primary key autoincrement not null, '
            .'"leave_id" integer not null, "step" varchar not null, "email" varchar not null, "token_hash" varchar not null, '
            .'"state" varchar not null default \'open\', "expires_at" datetime not null, "reminded_at" datetime null, '
            .'"used_at" datetime null, "created_at" datetime null, "updated_at" datetime null)');
        DB::statement('create unique index if not exists "leave_approval_tokens_token_hash_unique" on "leave_approval_tokens" ("token_hash")');
        DB::statement('create index if not exists "leave_approval_tokens_leave_id_step_index" on "leave_approval_tokens" ("leave_id", "step")');

        foreach (['hod', 'mgmt'] as $p) {
            foreach (['decision', 'email', 'name', 'signature', 'decided_at', 'comment'] as $c) {
                $type = $c === 'decided_at' ? 'datetime' : ($c === 'comment' ? 'text' : 'varchar');
                DB::statement("alter table \"leaves\" add column \"{$p}_{$c}\" {$type} null");
            }
        }
    }

    public function down(): void
    {
        // Additive-only policy: never drop on the live server.
    }
};
