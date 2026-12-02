<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->string('original_status', 40)->nullable()->after('status'); // status before an HR decision (kept forever)
            $table->string('review_decision', 20)->nullable()->after('reviewed_at'); // approved | rejected | retake
            $table->text('review_comment')->nullable()->after('review_decision');
            // Review queue: needs_review + not reviewed + not superseded, oldest first.
            $table->index(['needs_review', 'reviewed_at', 'superseded_at', 'server_time'], 'records_review_queue_idx');
            $table->index(['user_id', 'server_time']);
        });

        Schema::table('attendance_days', function (Blueprint $table) {
            $table->index(['work_date', 'day_status']); // overview counts and charts
        });

        Schema::table('users', function (Blueprint $table) {
            $table->index(['status', 'name']);
        });

        Schema::table('leaves', function (Blueprint $table) {
            $table->index(['status', 'start_date', 'end_date']);
        });
    }

    public function down(): void
    {
        Schema::table('leaves', fn (Blueprint $t) => $t->dropIndex(['status', 'start_date', 'end_date']));
        Schema::table('users', fn (Blueprint $t) => $t->dropIndex(['status', 'name']));
        Schema::table('attendance_days', fn (Blueprint $t) => $t->dropIndex(['work_date', 'day_status']));
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropIndex('records_review_queue_idx');
            $table->dropIndex(['user_id', 'server_time']);
            $table->dropColumn(['original_status', 'review_decision', 'review_comment']);
        });
    }
};
