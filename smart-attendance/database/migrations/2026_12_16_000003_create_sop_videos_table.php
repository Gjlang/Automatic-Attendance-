<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R14 SOP videos managed in Admin (title, order, show / hide), files on the private disk under sop/.
 * Plain SQL for SQLite 3.7.17. The two R13 files (sop/sop-1.mp4, sop/sop-2.mp4) are registered by the app the
 * first time the SOP pages open (SopVideo::adoptLegacy), so the migration itself never touches files.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create table if not exists "sop_videos" ("id" integer primary key autoincrement not null, '
            .'"title" varchar not null, "path" varchar not null, "original_name" varchar null, "size" integer null, '
            .'"sort_order" integer not null default \'0\', "active" tinyint(1) not null default \'1\', '
            .'"plays_on_iphone" tinyint(1) null, "check_note" varchar null, "uploaded_by" integer null, '
            .'"created_at" datetime null, "updated_at" datetime null)');
        DB::statement('create index if not exists "sop_videos_sort_order_index" on "sop_videos" ("sort_order")');
    }

    public function down(): void
    {
        // Additive-only policy: never drop on the live server.
    }
};
