<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * R27: company names are written "Sdn. Bhd." (config attendance.leave.companies). Saved leaves and users keep
 * the old spelling, so rename it here or the old forms lose their company tick. Data only, no schema change.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['Integrated', 'Media', 'Publishing'] as $c) {
            foreach (['leaves', 'users'] as $table) {
                DB::table($table)->where('company', "Bluedale {$c} (M) Sdn Bhd")->update(['company' => "Bluedale {$c} (M) Sdn. Bhd."]);
            }
        }
    }

    public function down(): void
    {
        foreach (['Integrated', 'Media', 'Publishing'] as $c) {
            foreach (['leaves', 'users'] as $table) {
                DB::table($table)->where('company', "Bluedale {$c} (M) Sdn. Bhd.")->update(['company' => "Bluedale {$c} (M) Sdn Bhd"]);
            }
        }
    }
};
