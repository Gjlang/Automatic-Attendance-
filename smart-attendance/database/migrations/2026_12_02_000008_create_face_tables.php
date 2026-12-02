<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('face_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('embedding_encrypted');           // Laravel "encrypted:array" cast, never readable in the DB
            $table->string('model_version', 100);
            $table->string('registration_photo_path')->nullable(); // private disk, random path
            $table->decimal('quality', 5, 4)->nullable();
            $table->foreignId('registered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('replaced_at')->nullable();   // a newer profile replaced this one (HR reset)
            $table->text('replaced_reason')->nullable();
            $table->timestamp('deleted_at')->nullable();    // biometric deletion (Phase 8 retention / leaver)
            $table->text('deleted_reason')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'replaced_at']);
        });

        // One row per face check (retries of an outage add new rows): append-only.
        Schema::create('face_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->constrained('attendance_attempts')->cascadeOnDelete();
            $table->foreignId('face_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->string('selfie_path')->nullable();      // private disk, random path
            $table->decimal('match_score', 6, 4)->nullable();
            $table->string('match_result', 40)->index();    // face_verified | rejected_face_mismatch | retry_face | pending_*
            $table->string('failure_reason', 100)->nullable();
            $table->unsignedTinyInteger('face_count')->nullable();
            $table->decimal('quality', 5, 4)->nullable();
            $table->string('model_version', 100)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('face_verifications');
        Schema::dropIfExists('face_profiles');
    }
};
