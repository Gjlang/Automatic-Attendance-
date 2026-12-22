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

    /** Unpaid leave types (UL, UL/MC, UL/EL): counted in the roster's UNPAID column with the no-check-in days. */
    public const UNPAID_TYPES = ['unpaid', 'medical_unpaid', 'emergency_unpaid'];

    /** Proof files per request (employee requests need at least one). */
    public const MAX_PROOFS = 3;

    public const STATUSES = ['pending', 'approved', 'rejected', 'cancelled'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date', 'attachments' => 'array', 'decided_at' => 'datetime', 'days' => 'integer',
            'hod_decided_at' => 'datetime', 'mgmt_decided_at' => 'datetime'];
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

    /**
     * The form's approval boxes. HOD: the HOD who signed from the email (R15); without the email step, the in-app
     * decision as before. Management (only after a HOD decided by email): signed from the email, or by HR in the app.
     * sig = which signature image (leaves.signature {who}) or null.
     *
     * @return list<array{title: string, testid: string, decision: ?string, sig: ?string, name: ?string, note: ?string, date: ?\Illuminate\Support\Carbon}>
     */
    public function approvalBoxes(): array
    {
        $decided = in_array($this->status, ['approved', 'rejected'], true);
        $byEmail = $this->hod_decided_at !== null || $this->mgmt_decided_at !== null; // mgmt only: Super Admin skipped the HOD
        $boxes = [[
            'title' => "HOD's Approval", 'testid' => 'hod-box',
            'decision' => $this->hod_decision ?? (! $byEmail && $decided ? $this->status : null),
            'sig' => $this->hod_signature ? 'hod' : (! $byEmail && $this->approver_signature ? 'approver' : null),
            'name' => $byEmail ? $this->hod_name : ($decided ? $this->approver?->name : null),
            'note' => $byEmail ? $this->hod_comment : ($decided ? $this->decision_reason : null),
            'date' => $byEmail ? $this->hod_decided_at : $this->decided_at,
            'skipped' => $this->hod_decided_at === null && $this->mgmt_decided_at !== null,
        ]];
        if ($byEmail) {
            $m = $this->mgmt_decision ?? ($this->hod_decision === 'approved' && $decided ? $this->status : null);
            $boxes[] = [
                'title' => "Management's Approval", 'testid' => 'management-box', 'decision' => $m,
                'sig' => $this->mgmt_signature ? 'management' : ($m && $this->approver_signature ? 'approver' : null),
                'name' => $this->mgmt_name ?? ($m ? $this->approver?->name : null),
                'note' => $this->mgmt_decided_at ? $this->mgmt_comment : ($m ? $this->decision_reason : null),
                'date' => $this->mgmt_decided_at ?? ($m ? $this->decided_at : null),
            ];
        }

        return $boxes;
    }

    /** Private-disk path of a signature: applicant | approver | hod | management. */
    public function signaturePath(string $who): ?string
    {
        return match ($who) { 'applicant' => $this->applicant_signature, 'hod' => $this->hod_signature, 'management' => $this->mgmt_signature, default => $this->approver_signature };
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
