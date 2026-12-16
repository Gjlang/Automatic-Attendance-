<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One no-login "Review and sign" link: one approver (email) for one step (hod | management) of one leave.
 * Only sha256(token) is stored. state: open | used (this person decided) | closed (someone else decided the step,
 * or the leave was decided in the app) | replaced (a newer email to the same person: reminder or HR resend).
 */
class LeaveApprovalToken extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'reminded_at' => 'datetime', 'used_at' => 'datetime'];
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function leave(): BelongsTo
    {
        return $this->belongsTo(Leave::class);
    }
}
