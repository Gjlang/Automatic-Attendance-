<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Optional rejection reason on a borrow request, and a per-loan count of overdue reminders sent. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loan_requests', fn (Blueprint $t) => $t->string('rejection_reason', 500)->nullable()->after('decided_at'));
        Schema::table('loans', fn (Blueprint $t) => $t->unsignedSmallInteger('overdue_reminders_sent')->default(0)->after('last_reminder_at'));
    }

    public function down(): void
    {
        Schema::table('loan_requests', fn (Blueprint $t) => $t->dropColumn('rejection_reason'));
        Schema::table('loans', fn (Blueprint $t) => $t->dropColumn('overdue_reminders_sent'));
    }
};
