<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Two columns on purpose:
        //  status     = lifecycle of the record: open | closed | missing_checkout | no_scan (row made by close-day)
        //  day_status = what the day means for HR: present | late | absent | on_leave | holiday | missing_checkout | pending_review
        Schema::table('attendance_days', function (Blueprint $table) {
            $table->string('day_status', 30)->nullable()->index()->after('status');
            $table->timestamp('opened_at')->nullable()->change(); // null for absent / leave / holiday rows
            $table->unsignedInteger('break_minutes')->default(0)->after('total_minutes');
            $table->index(['user_id', 'work_date']);
        });

        Schema::create('attendance_breaks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_day_id')->constrained()->cascadeOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('source', 30)->default('employee'); // employee | auto_checkout
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_breaks');
        Schema::table('attendance_days', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'work_date']);
            $table->dropColumn(['day_status', 'break_minutes']);
        });
    }
};
