<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Log tables are append-only in the application (models throw on update/delete, no routes change them).
 * Database-level safeguard for MySQL: see database/sql/revoke_log_updates.sql (run it as the DB admin for the
 * application user after migrating).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correction_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attendance_record_id')->nullable()->constrained()->nullOnDelete();
            $table->date('work_date')->index();
            $table->json('requested_change');                 // {"check_in": "08:50", "check_out": "18:05"}
            $table->text('reason');
            $table->string('attachment_path')->nullable();    // private disk
            $table->string('status', 20)->default('pending')->index(); // pending | approved | rejected
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'work_date']);
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->foreignId('correction_request_id')->nullable()->after('attempt_id')->constrained()->nullOnDelete();
        });

        Schema::table('attendance_days', function (Blueprint $table) {
            $table->text('note')->nullable()->after('day_status'); // e.g. authorised absence evidence note
        });

        // Append-only: logins, failed logins, logouts, password resets, lockouts, role changes, device revocations.
        Schema::create('security_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('email')->nullable();
            $table->string('event', 40)->index();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 20);                 // logs | report
            $table->json('log_types');                  // log type keys, or [report type]
            $table->json('filters')->nullable();
            $table->string('format', 10);               // xlsx | csv | pdf
            $table->string('status', 20)->default('queued')->index(); // queued | processing | ready | failed | expired
            $table->string('file_path')->nullable();
            $table->unsignedInteger('row_count')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });

        // Append-only: one row per finished export.
        Schema::create('export_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('export_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);
            $table->json('log_types');
            $table->json('filters')->nullable();
            $table->string('format', 10);
            $table->unsignedInteger('row_count')->default(0);
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('export_logs');
        Schema::dropIfExists('exports');
        Schema::dropIfExists('security_logs');
        Schema::table('attendance_days', fn (Blueprint $t) => $t->dropColumn('note'));
        Schema::table('attendance_records', fn (Blueprint $t) => $t->dropConstrainedForeignId('correction_request_id'));
        Schema::dropIfExists('correction_requests');
    }
};
