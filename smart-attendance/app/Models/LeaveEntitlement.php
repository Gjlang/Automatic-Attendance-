<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Annual leave of one employee for one year (Admin > Leave > Leave board). Missing row = the year's defaults. */
class LeaveEntitlement extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['eligible' => 'boolean', 'year' => 'integer', 'entitled_days' => 'integer', 'carried_forward_days' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
