<?php

namespace App\Mail;

use App\Mail\Concerns\TracksDelivery;
use App\Models\Leave;
use App\Services\LeaveApprovalService;
use App\Services\LeaveService;
use App\Support\LeaveFormPdf;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Storage;

/**
 * "HOD APPROVAL" / "MANAGEMENT APPROVAL" (subject exactly that): leave summary, for management also the HOD's name,
 * signature and time, and one "Review and sign" button. Queued encrypted: the job row holds the personal link.
 */
class LeaveApprovalMail extends Mailable implements ShouldQueue, ShouldBeEncrypted
{
    use Queueable, TracksDelivery;

    public int $tries = 3;

    public function __construct(public int $leaveId, public string $step, public string $url, public bool $reminder = false, public bool $info = false) {}

    public function envelope(): Envelope
    {
        // "HOD APPROVAL - GV - Gilang": every email names the employee "ID - Name" (R23).
        $who = Leave::with('user')->find($this->leaveId)?->user?->label();

        return new Envelope(subject: LeaveApprovalService::STEPS[$this->step]['subject'].($who ? ' - '.$who : '').($this->info ? ' (for your information)' : ''));
    }

    public function content(): Content
    {
        $leave = Leave::with('user.department')->findOrFail($this->leaveId);
        $sig = $this->step === 'management' && $leave->hod_signature && Storage::disk(LeaveService::PROOF_DISK)->exists($leave->hod_signature)
            ? Storage::disk(LeaveService::PROOF_DISK)->get($leave->hod_signature) : null;

        return new Content(markdown: 'mail.leave-approval', with: [
            'leave' => $leave,
            'summary' => app(LeaveApprovalService::class)->summary($leave),
            'stepLabel' => LeaveApprovalService::STEPS[$this->step]['label'],
            'isManagement' => $this->step === 'management' && $leave->hod_decided_at !== null, // HOD panel only once a HOD signed
            'hodSignature' => $sig,
            'url' => $this->url,
            'reminder' => $this->reminder,
            'info' => $this->info,
            'hods' => $this->info ? app(LeaveApprovalService::class)->approvers($leave, 'hod') : [],
            'days' => LeaveApprovalService::LINK_DAYS,
        ]);
    }

    /** The leave form as PDF: the letter, then the employee's attachments (MC, photos), so approvers can check them. */
    public function attachments(): array
    {
        $leave = Leave::find($this->leaveId);

        return $leave ? [Attachment::fromData(fn () => LeaveFormPdf::make($leave), 'leave-form-'.$leave->start_date->format('Y-m-d').'.pdf')
            ->withMime('application/pdf')] : [];
    }
}
