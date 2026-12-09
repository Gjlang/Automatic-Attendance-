<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Archived ("deleted") employees: one nullable column. Additive only; no row is changed, nothing is dropped. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->timestamp('archived_at')->nullable());
    }

    public function down(): void
    {
        // Additive-only policy: never drop on the live server. (Old SQLite cannot drop a column anyway.)
    }
};
