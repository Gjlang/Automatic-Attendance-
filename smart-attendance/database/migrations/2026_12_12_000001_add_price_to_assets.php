<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Optional price per asset (RM), shown in the stock tables. Additive only: one nullable column, existing rows stay empty. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assets', fn (Blueprint $t) => $t->decimal('price', 12, 2)->nullable());
    }

    public function down(): void
    {
        // Additive-only policy: never drop on the live server. (Old SQLite cannot drop a column anyway.)
    }
};
