<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Retention / leaver process
            $table->boolean('legal_hold')->default(false)->index();     // nothing of this person is purged while set
            $table->string('legal_hold_reason')->nullable();
            $table->timestamp('biometric_delete_after')->nullable()->index(); // set on deactivation
            $table->timestamp('biometric_deleted_at')->nullable();
            // 2FA (TOTP) for admin roles
            $table->text('two_factor_secret')->nullable();               // encrypted
            $table->text('two_factor_recovery_codes')->nullable();       // encrypted, hashed codes
            $table->timestamp('two_factor_confirmed_at')->nullable();
            // Password hygiene
            $table->boolean('must_change_password')->default(false);
            $table->timestamp('password_changed_at')->nullable();
        });

        Schema::create('password_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('password_hash');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['user_id', 'id']);
        });

        Schema::create('privacy_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);               // access | correction | deletion | objection | concern
            $table->text('details');
            $table->string('status', 20)->default('open')->index(); // open | in_progress | completed | rejected
            $table->date('due_date')->index();        // PDPA: reply to access/correction requests within 21 days
            $table->text('response')->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('privacy_requests');
        Schema::dropIfExists('password_histories');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['legal_hold', 'legal_hold_reason', 'biometric_delete_after', 'biometric_deleted_at',
                'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'must_change_password', 'password_changed_at']);
        });
    }
};
