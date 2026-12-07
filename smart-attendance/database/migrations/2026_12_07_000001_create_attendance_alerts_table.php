<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per pending / rejected attempt that HR may be told about (notifications_enabled). No personal data:
        // ids, the result code and delivery state only. The message itself is built when it is sent.
        Schema::create('attendance_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->unique()->constrained('attendance_attempts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->string('status', 40);                       // the attempt's final_result when the alert was created
            $table->string('state', 20)->default('queued');     // queued | sent | throttled | resolved | no_recipients
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'work_date', 'state']);
            $table->index(['state', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_alerts');
    }
};
