<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes attempt_id on the attempt's child tables. SQLite does not index foreign keys by itself, so lookups such as
 * the "Verifying..." status (attendance_records by attempt_id) scanned the whole table. Indexes only: no data change.
 * MySQL already indexes foreign keys; there the existing index is kept and nothing is added.
 * SQLite: plain CREATE INDEX IF NOT EXISTS (Schema::hasIndex reads pragma_index_list, missing on SQLite 3.7.17).
 */
return new class extends Migration
{
    private const TABLES = ['attendance_records', 'face_verifications', 'liveness_checks', 'gps_readings'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (DB::getDriverName() === 'sqlite') {
                DB::statement("CREATE INDEX IF NOT EXISTS {$table}_attempt_id_index ON {$table} (attempt_id)");
            } elseif (! Schema::hasIndex($table, ['attempt_id'])) {
                Schema::table($table, fn (Blueprint $t) => $t->index('attempt_id'));
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (DB::getDriverName() === 'sqlite') {
                DB::statement("DROP INDEX IF EXISTS {$table}_attempt_id_index");
            } elseif (Schema::hasIndex($table, "{$table}_attempt_id_index")) { // only the ones this migration added
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex(['attempt_id']));
            }
        }
    }
};
