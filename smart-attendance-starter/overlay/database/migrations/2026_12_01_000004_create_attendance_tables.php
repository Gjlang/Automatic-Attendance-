<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trusted_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_token_hash', 64)->unique();
            $table->string('fingerprint_hash', 64)->nullable();
            $table->string('label')->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('attendance_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trusted_device_id')->nullable()->constrained()->nullOnDelete();
            $table->string('nonce', 64);
            $table->string('type', 10); // in | out
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('device_time')->nullable();
            $table->timestamp('server_time');
            $table->string('final_result')->nullable();
            $table->json('flags')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'server_time']);
        });

        Schema::create('attendance_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('work_date')->index();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            // Plain columns (no FK) because attendance_records points back to the day.
            $table->unsignedBigInteger('check_in_record_id')->nullable();
            $table->unsignedBigInteger('check_out_record_id')->nullable();
            $table->foreignId('trusted_device_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('expected_end_at')->nullable();
            $table->unsignedInteger('total_minutes')->nullable();
            $table->string('status', 30)->default('open'); // open | closed | missing_checkout
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });

        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attendance_day_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attempt_id')->nullable()->constrained('attendance_attempts')->nullOnDelete();
            $table->string('type', 10); // in | out
            $table->timestamp('server_time')->index();
            $table->string('status', 40)->index(); // present_on_time | present_late | checked_out | early_departure
            $table->string('source', 30)->default('auto'); // auto | manual_correction
            $table->boolean('needs_review')->default(false)->index();
            $table->string('review_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('attendance_days');
        Schema::dropIfExists('attendance_attempts');
        Schema::dropIfExists('trusted_devices');
    }
};
