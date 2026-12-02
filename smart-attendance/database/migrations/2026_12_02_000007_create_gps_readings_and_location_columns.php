<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only: no updated_at, the model blocks update/delete.
        Schema::create('gps_readings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->constrained('attendance_attempts')->cascadeOnDelete();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('accuracy_m', 8, 2);
            $table->decimal('distance_m', 10, 2)->nullable(); // server-side Haversine, null if office not configured
            $table->json('flags')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
            $table->index(['latitude', 'longitude']);
        });

        Schema::table('attendance_attempts', function (Blueprint $table) {
            $table->string('location_result', 40)->nullable()->index()->after('final_result');
            $table->decimal('distance_m', 10, 2)->nullable()->after('location_result');
            $table->decimal('accuracy_m', 8, 2)->nullable()->after('distance_m');
            $table->boolean('location_borderline')->default(false)->after('accuracy_m');
            $table->json('gps_flags')->nullable()->after('location_borderline');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_attempts', function (Blueprint $table) {
            $table->dropColumn(['location_result', 'distance_m', 'accuracy_m', 'location_borderline', 'gps_flags']);
        });
        Schema::dropIfExists('gps_readings');
    }
};
