<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One scheduled report on one day (unique per type and date): running | sent | skipped | failed. */
class ReportRun extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['run_date' => 'date', 'sent_at' => 'datetime'];
    }
}
