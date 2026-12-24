<?php

namespace App\Services;

use App\Mail\LeaveApprovalMail;
use App\Models\Leave;
use App\Models\LeaveApprovalToken;
use App\Models\LeaveType;
use App\Models\MailDelivery;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\LeaveUpdate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Two-step leave approval by email, no login (R15):
 *   1. "HOD APPROVAL" to Settings leave_hod_emails; 2. after a HOD approves and signs, "MANAGEMENT APPROVAL" to
 *   leave_management_emails. The first person to decide a step wins; a rejection at either step ends it.
 * Each email has a personal "Review and sign" link: random token (only its SHA-256 is stored), signed URL, expires
 * after LINK_DAYS, works once, one open link per approver per step. The applicant never gets their own request (and
 * the HOD who approved is skipped at the management step). HR can still decide in the app at any time.
 * The leave stays "pending" until the final decision, so the leave board, overlaps and Withdraw work as before.
 */
class LeaveApprovalService
{
    public const LINK_DAYS = 2;

    public const REMIND_AFTER_HOURS = 24;

    public const STEPS = [
        'hod' => ['setting' => 'leave_hod_emails', 'subject' => 'HOD APPROVAL', 'prefix' => 'hod', 'label' => 'HOD'],
        'management' => ['setting' => 'leave_management_emails', 'subject' => 'MANAGEMENT APPROVAL', 'prefix' => 'mgmt', 'label' => 'Management'],
    ];

    public function __construct(private LeaveService $leaves) {}

    /**
     * The step's addresses, without the applicant (and without the HOD who approved, at the management step, unless
     * that HOD is Management: R28, a form they signed as HOD before R27 may get their Management signature too).
     */
    public function approvers(Leave $leave, string $step): array
    {
        $skip = array_filter([Str::lower((string) $leave->user?->email), $step === 'management' && ! $this->isManagement($leave->hod_email) ? Str::lower((string) $leave->hod_email) : null]);

        return array_values(array_filter(array_diff(LoanService::emailList(Setting::get(self::STEPS[$step]['setting'])), $skip),
            fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    }

    /** The step waiting for a decision (the step of the latest email), or null: decided, or never sent by email. */
    public function currentStep(Leave $leave): ?string
    {
        return $leave->status === 'pending'
            ? LeaveApprovalToken::where('leave_id', $leave->id)->orderByDesc('id')->value('step')
            : null;
    }

    /** A new request: HOD step; when no HOD is left (the applicant is the only one), straight to management. */
    public function start(Leave $leave): int
    {
        foreach (array_keys(self::STEPS) as $step) {
            if ($this->approvers($leave, $step)) {
                return $this->send($leave, $step);
            }
        }

        return 0;
    }

    /**
     * A new link + email for each approver of the step (or only $only); their older open link of this step is
     * marked "replaced" and stops working. Returns the number of emails queued.
     */
    public function send(Leave $leave, string $step, bool $reminder = false, ?array $only = null): int
    {
        $emails = $only ?? $this->approvers($leave, $step);
        foreach ($emails as $email) {
            LeaveApprovalToken::where(['leave_id' => $leave->id, 'step' => $step, 'email' => $email, 'state' => 'open'])
                ->update(['state' => 'replaced', 'updated_at' => now()]);
            $raw = Str::random(48);
            $token = LeaveApprovalToken::create([
                'leave_id' => $leave->id, 'step' => $step, 'email' => $email, 'token_hash' => LeaveApprovalToken::hash($raw),
                'state' => 'open', 'expires_at' => now()->addDays(self::LINK_DAYS), 'reminded_at' => $reminder ? now() : null,
            ]);
            // Relative signature (as the loan links): the token is the secret, the signature adds the expiry check.
            $url = url(URL::temporarySignedRoute('leave-approval.show', $token->expires_at, ['token' => $raw], absolute: false));
            MailDelivery::queue('leave_'.$step, $leave->id, $email, new LeaveApprovalMail($leave->id, $step, $url, $reminder));
        }
        // R27: Management gets its own link at the HOD step too: a Management approval is final (HOD not needed).
        if ($step === 'hod' && ! $reminder && $only === null) {
            $mgmt = array_values(array_diff($this->approvers($leave, 'management'), $emails));
            foreach ($mgmt as $email) {
                LeaveApprovalToken::where(['leave_id' => $leave->id, 'step' => 'hod', 'email' => $email, 'state' => 'open'])
                    ->update(['state' => 'replaced', 'updated_at' => now()]);
                $raw = Str::random(48);
                $token = LeaveApprovalToken::create([
                    'leave_id' => $leave->id, 'step' => 'hod', 'email' => $email, 'token_hash' => LeaveApprovalToken::hash($raw),
                    'state' => 'open', 'expires_at' => now()->addDays(self::LINK_DAYS),
                ]);
                $url = url(URL::temporarySignedRoute('leave-approval.show', $token->expires_at, ['token' => $raw], absolute: false));
                MailDelivery::queue('leave_management', $leave->id, $email, new LeaveApprovalMail($leave->id, 'management', $url));
            }
            $emails = array_merge($emails, $mgmt);
        }

        return count($emails);
    }

    /** HR "Resend email" (reason required, audited): new links for the waiting step; a request never emailed starts at HOD. */
    public function resend(Leave $leave, User $actor, string $reason): int
    {
        $actor->refuseOwn($leave->user_id, 'reason', 'resend the approval email');
        if ($leave->status !== 'pending') {
            throw ValidationException::withMessages(['reason' => "This leave is already {$leave->status}."]);
        }
        $step = $this->currentStep($leave);
        $sent = $step ? $this->send($leave, $step) : $this->start($leave);
        if ($sent === 0) {
            throw ValidationException::withMessages(['reason' => 'Nobody to email: set the HOD / Management addresses in Admin > Settings.']);
        }
        ActivityLogger::audit('leave.approval_resent', $leave, null, ['step' => $step ?? 'hod', 'emails' => $sent], $reason);

        return $sent;
    }

    /** leaves:approval-reminders: an approver who has not decided after 24 hours gets the email once more (new link). */
    public function remind(): int
    {
        $sent = 0;
        $due = LeaveApprovalToken::with('leave.user')->where('state', 'open')->whereNull('reminded_at')
            ->where('created_at', '<=', now()->subHours(self::REMIND_AFTER_HOURS))->get();
        foreach ($due as $t) {
            if (! $t->leave || $this->currentStep($t->leave) !== $t->step || ! in_array($t->email, $this->approvers($t->leave, $t->step), true)) {
                $t->update(['reminded_at' => now()]); // nothing to remind (decided, other step, or no longer an approver)

                continue;
            }
            $sent += $this->send($t->leave, $t->step, true, [$t->email]);
        }

        return $sent;
    }

    public function find(string $raw): ?LeaveApprovalToken
    {
        return LeaveApprovalToken::with('leave.user.department')->where('token_hash', LeaveApprovalToken::hash($raw))->first();
    }

    /** Why this link cannot be used now (plain words), or null when the approver can decide. */
    public function problem(?LeaveApprovalToken $t): ?string
    {
        $leave = $t?->leave;
        $p = $t ? self::STEPS[$t->step]['prefix'] : null;

        return match (true) {
            ! $t || ! $leave => 'This link is not valid. Please use the button in the latest email.',
            $leave->status === 'cancelled' => 'This leave request was cancelled. This link is no longer valid. Nothing more to do.',
            $t->state === 'used' => 'You already '.($leave->{$p.'_decision'} ?? 'decided').' this request on '.$leave->{$p.'_decided_at'}?->format('d M Y H:i').'. Thank you.',
            $t->state === 'replaced' => 'A newer "'.self::STEPS[$t->step]['subject'].'" email replaced this link. Please use the button in the latest email.',
            $leave->{$p.'_decided_at'} !== null => 'Already decided: '.$leave->{$p.'_decision'}.' by '.$leave->{$p.'_name'}.' on '.$leave->{$p.'_decided_at'}->format('d M Y H:i').'. Nothing more to do.',
            $leave->status !== 'pending' => "Already decided: this leave is {$leave->status}. Nothing more to do.",
            $t->state !== 'open' => 'Already decided. Nothing more to do.',
            $this->currentStep($leave) !== $t->step => 'This step is finished. Nothing more to do.',
            $t->expires_at->isPast() => 'This link has expired (links work for '.self::LINK_DAYS.' days). Please ask HR to resend the email.',
            Str::lower((string) $leave->user?->email) === $t->email => 'Nobody can approve their own request.',
            default => null,
        };
    }

    /**
     * Approve (signature required) or reject (reason required). One conditional UPDATE decides the step, so two
     * approvers pressing at the same time cannot both win. Returns the message for the page.
     */
    public function decide(LeaveApprovalToken $t, string $decision, ?string $signature, ?string $comment): string
    {
        if ($problem = $this->problem($t)) {
            throw ValidationException::withMessages(['decision' => $problem]);
        }
        $comment = trim((string) $comment) ?: null;
        if ($decision === 'reject' && ! $comment) {
            throw ValidationException::withMessages(['comment' => 'Please write the reason for rejecting.']);
        }
        if ($decision === 'approve' && ! $signature) {
            throw ValidationException::withMessages(['signature' => 'Please sign in the box to approve.']);
        }

        return $this->record($t->leave, $t->step, $t->email, User::whereRaw('lower(email) = ?', [$t->email])->first(), $decision, $signature, $comment, $t);
    }

    /**
     * Approve / reject in the app while the leave is in the email flow: it signs the step that is waiting (HOD or
     * Management), exactly as the email link would; only the Management step makes the leave approved. Allowed for
     * that step's addresses and for HR (manage-employees). Returns null when the leave is not in the email flow
     * (HR-recorded or older requests): HR then decides directly as before.
     */
    public function decideInApp(Leave $leave, User $actor, string $decision, ?string $signature, ?string $comment, bool $direct = false): ?string
    {
        $step = $leave->status === 'pending' ? $this->currentStep($leave) : null;
        if (! $step) {
            return null;
        }
        $email = Str::lower((string) $actor->email);
        abort_unless($this->canSignInApp($leave, $actor, $step), 403);
        // Super Admin (Management) may skip the HOD step and give the final approval straight away.
        if ($direct && $step === 'hod' && $decision === 'approve') {
            abort_unless($this->canApproveDirectly($leave, $actor), 403);
            $step = 'management';
        }
        $actor->refuseOwn($leave->user_id, 'reason', 'approve or reject leave');
        if ($step === 'management' && $email === Str::lower((string) $leave->hod_email) && ! $this->isManagement($email)) {
            throw ValidationException::withMessages(['reason' => 'You signed the HOD step. Another person must give the Management approval.']);
        }
        $comment = trim((string) $comment) ?: null;
        if ($decision === 'reject' && ! $comment) {
            throw ValidationException::withMessages(['reason' => 'Please give a reason to reject this leave.']);
        }
        if ($decision === 'approve' && ! $signature) {
            throw ValidationException::withMessages(['signature' => 'Please sign to approve this leave form.']);
        }

        return $this->record($leave, $step, $email, $actor, $decision, $signature, $comment, null);
    }

    /** Super Admin may approve a request still waiting for the HOD directly (final approval, HOD step skipped). */
    public function canApproveDirectly(Leave $leave, User $user): bool
    {
        return $user->hasRole('Super Admin') && $this->currentStep($leave) === 'hod';
    }

    /** Who may sign the waiting step in the app: that step's addresses, Management (any step), or HR. */
    public function canSignInApp(Leave $leave, User $user, ?string $step = null): bool
    {
        $step ??= $leave->status === 'pending' ? $this->currentStep($leave) : null;
        $email = Str::lower((string) $user->email);

        return $step !== null && ($user->can('manage-employees') || in_array($email, $this->approvers($leave, $step), true)
            || in_array($email, $this->approvers($leave, 'management'), true));
    }

    /** R27: an approval by a Management address (Settings leave_management_emails) is the final one. */
    public function isManagement(?string $email): bool
    {
        return in_array(Str::lower((string) $email), LoanService::emailList(Setting::get(self::STEPS['management']['setting'])), true);
    }

    /** Records one step's decision (from the email link $t, or in the app when $t is null). */
    private function record(Leave $leave, string $step, string $email, ?User $user, string $decision, ?string $signature, ?string $comment, ?LeaveApprovalToken $t): string
    {
        if ($step === 'hod' && $decision === 'approve' && $this->isManagement($email)) {
            $step = 'management'; // R27: Management approved at the HOD step: final, nobody else needs to sign
        }
        $p = self::STEPS[$step]['prefix'];
        $approved = $decision === 'approve';
        $final = ! $approved || $step === 'management';
        $sig = $signature ? $this->leaves->storeSignature($leave, $step, $signature) : null;

        $changed = Leave::whereKey($leave->id)->where('status', 'pending')->whereNull($p.'_decided_at')->update(array_filter([
            $p.'_decision' => $approved ? 'approved' : 'rejected',
            $p.'_email' => $email,
            $p.'_name' => $user?->name ?? $email,
            $p.'_signature' => $sig,
            $p.'_decided_at' => now(),
            $p.'_comment' => $comment,
            'status' => $final ? ($approved ? 'approved' : 'rejected') : null,
            'decided_at' => $final ? now() : null,
            'decision_reason' => $final ? $comment : null,
            'approved_by' => $final ? $user?->id : null,
            'updated_at' => now(),
        ], fn ($v) => $v !== null));
        if ($changed === 0) {
            if ($sig) {
                Storage::disk(LeaveService::PROOF_DISK)->delete($sig);
            }
            throw ValidationException::withMessages([$t ? 'decision' : 'reason' => ($t ? $this->problem($t->fresh('leave')) : null) ?? 'Someone else decided first.']);
        }
        $t?->update(['state' => 'used', 'used_at' => now()]);
        // A final decision closes every open link (also the HOD's, when Management approved directly).
        LeaveApprovalToken::where(['leave_id' => $leave->id, 'state' => 'open'])->when(! $final, fn ($q) => $q->where('step', $step))->update(['state' => 'closed', 'updated_at' => now()]);
        $leave->refresh();

        $synced = $final && $approved ? $this->leaves->syncDays($leave, true) : 0;
        ActivityLogger::audit('leave.'.$step.'_'.($approved ? 'approved' : 'rejected'), $leave, ['status' => 'pending'],
            ['status' => $leave->status, 'step' => $step, 'by_email' => $email, 'by_name' => $leave->{$p.'_name'}, 'via' => $t ? 'email' : 'app']
            + ($step === 'management' && ! $leave->hod_decided_at ? ['hod_skipped' => true] : [])
            + ($synced ? ['attendance_days_updated' => $synced] : []), $comment);

        if (! $final) {
            $next = $this->send($leave, 'management');

            return $next
                ? 'Thank you: approved and signed. The request now goes to Management for the final approval.'
                : 'Thank you: approved and signed. No Management address is set, so HR will give the final approval in the app.';
        }
        if ($leave->user?->isActive()) {
            try {
                $leave->user->notify(new LeaveUpdate('decided', $leave));
            } catch (\Throwable $e) {
                report($e); // an email problem never undoes the decision
            }
        }

        return $approved ? 'Thank you: the leave is approved. The employee gets an email with the form.' : 'Rejected. The employee gets an email with your reason.';
    }

    /**
     * The short summary in both emails and on the page: employee, company, type, dates, working days, reason,
     * annual leave balance, documents.
     *
     * @return array<string, string>
     */
    public function summary(Leave $leave): array
    {
        $b = $this->leaves->balance($leave->user, (int) $leave->start_date->year);
        $files = count($leave->attachments ?? []);

        return [
            'Employee' => $leave->user->label(),
            'Company' => $leave->company ?: '-',
            'Leave type' => LeaveType::labels()[$leave->type] ?? ucfirst($leave->type),
            'Dates' => $leave->start_date->format('D d M Y').($leave->start_date->isSameDay($leave->end_date) ? '' : ' to '.$leave->end_date->format('D d M Y')),
            'Working days' => (string) ($leave->days ?? $this->leaves->workingDays($leave->user, $leave->start_date, $leave->end_date)),
            'Reason' => $leave->note ?: '-',
            'Annual leave balance' => $b['eligible'] ? "{$b['balance']} of {$b['entitlement']} day(s) left in {$b['year']}" : 'No annual leave entitlement',
            'Document attached' => $files ? "Yes ({$files} file(s), in the attached PDF after the letter)"
                : (in_array($leave->type, Leave::PROOF_TYPES, true) ? 'No, not yet' : 'Not needed'),
        ];
    }

    /** A stored signature as a data: URL for the page (CSP allows data: images), or null. */
    public static function signatureDataUrl(?string $path): ?string
    {
        return $path && Storage::disk(LeaveService::PROOF_DISK)->exists($path)
            ? 'data:image/png;base64,'.base64_encode(Storage::disk(LeaveService::PROOF_DISK)->get($path))
            : null;
    }
}
