<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('employee_id')->nullable()->unique();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('work_schedule_id')->nullable()->constrained()->nullOnDelete();
            $table->string('position')->nullable();
            $table->string('status')->default('active'); // active | inactive
            $table->timestamp('face_registered_at')->nullable();
            $table->timestamp('consent_accepted_at')->nullable();
            $table->string('consent_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('department_id');
            $table->dropConstrainedForeignId('work_schedule_id');
            $table->dropUnique(['employee_id']);
            $table->dropColumn(['employee_id', 'position', 'status', 'face_registered_at', 'consent_accepted_at', 'consent_version']);
        });
    }
};
