<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only: one row per liveness check of an attempt (separate from face matching).
        Schema::create('liveness_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->constrained('attendance_attempts')->cascadeOnDelete();
            $table->decimal('score', 6, 4)->nullable();
            $table->string('result', 40)->index();      // liveness_passed | rejected_liveness | pending_liveness_service_unavailable
            $table->string('challenge', 20)->nullable(); // none | blink | turn_head (server-issued, tied to the nonce)
            $table->string('reason', 100)->nullable();
            $table->string('model_version', 100)->nullable();
            $table->json('signals')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });

        // Liveness test lab (Super Admin): measured scores per sample type, used to tune thresholds. No images kept.
        Schema::create('liveness_lab_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sample_type', 30)->index();  // live_face | printed_photo | screen_photo | video_replay | other
            $table->string('challenge', 20)->nullable();
            $table->decimal('score', 6, 4)->nullable();
            $table->boolean('passed')->nullable();
            $table->string('reason', 100)->nullable();
            $table->string('model_version', 100)->nullable();
            $table->json('signals')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::table('face_verifications', function (Blueprint $table) {
            $table->string('phash', 16)->nullable()->index()->after('selfie_path'); // 64-bit dHash, hex
            $table->json('frame_paths')->nullable()->after('phash');               // rest of the burst (private disk)
        });

        // Per-check summary so the dashboard can show GPS, face and liveness separately.
        Schema::table('attendance_attempts', function (Blueprint $table) {
            $table->string('face_result', 40)->nullable()->index()->after('gps_flags');
            $table->decimal('face_score', 6, 4)->nullable()->after('face_result');
            $table->string('liveness_result', 40)->nullable()->index()->after('face_score');
            $table->decimal('liveness_score', 6, 4)->nullable()->after('liveness_result');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_attempts', function (Blueprint $table) {
            $table->dropColumn(['face_result', 'face_score', 'liveness_result', 'liveness_score']);
        });
        Schema::table('face_verifications', function (Blueprint $table) {
            $table->dropColumn(['phash', 'frame_paths']);
        });
        Schema::dropIfExists('liveness_lab_tests');
        Schema::dropIfExists('liveness_checks');
    }
};
