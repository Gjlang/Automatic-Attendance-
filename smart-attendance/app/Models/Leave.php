<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Leave extends Model
{
    use HasFactory;

    /** Built-in types, in the order of the paper leave form ("other" stays for older records). */
    public const TYPES = ['annual', 'emergency', 'sick', 'unpaid', 'medical_unpaid', 'emergency_unpaid', 'other'];

    /** Types the paper form marks "(attached document)": proof is required. */
    public const PROOF_TYPES = ['emergency', 'sick', 'medical_unpaid', 'emergency_unpaid'];

    /** Of those, may be sent without the document; the MC is added later on My leave ("Add document"). */
    public const PROOF_LATER_TYPES = ['sick'];

    /** Taken from the annual leave entitlement ("Emergency Leave (AL)" counts as annual leave). */
    public const ANNUAL_TYPES = ['annual', 'emergency'];

    /** Counted as "No of Medical Leave Taken". */
    public const MEDICAL_TYPES = ['sick', 'medical_unpaid'];

    /** Proof files per request (employee requests need at least one). */
    public const MAX_PROOFS = 3;

    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'attachments' => 'array', 'decided_at' => 'datetime', 'days' => 'integer'];
    }

    public function keyHolder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'key_holder_id');
    }

    /** Days of notice the applicant gave (date applied to first day of leave). */
    public function noticeDays(): int
    {
        return (int) ($this->created_at ?? now())->copy()->startOfDay()->diffInDays($this->start_date, false);
    }

    /** Annual leave asked for with less notice than the form's rule: shown to HR, never blocked. */
    public function shortNotice(): bool
    {
        return $this->type === 'annual' && $this->noticeDays() < (int) config('attendance.leave.notice_days');
    }

    /** Needs a document, has none yet, and is still open or approved: HR sees "No document yet". */
    public function missingProof(): bool
    {
        return in_array($this->type, self::PROOF_TYPES, true) && empty($this->attachments)
            && in_array($this->status, ['pending', 'approved'], true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
