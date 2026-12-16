<?php

namespace App\Notifications;

use App\Models\Leave;
use App\Models\LeaveType;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Leave emails (queued, after commit) + in-app notice. $kind: submitted (to HR / Super Admins / configured addresses,
 * with a link to the review page; the proof files are never attached), proof_added (same people: a document such as
 * the MC was added later), decided (to the employee: approved or rejected with the reason; approved without the
 * document yet also asks them to add it). Same look as the loan emails (markdown mail, panel, one button).
 */
class LeaveUpdate extends Notification implements ShouldQueue
{
    use Queueable;

    public string $kind = '';

    public ?Leave $leave = null;

    public function __construct(string $kind = '', ?Leave $leave = null)
    {
        $this->kind = $kind;
        $this->leave = $leave;
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? ['mail'] : ['database', 'mail'];
    }

    /** Checked when the queue sends it: "submitted" only while still pending (nothing about a withdrawn request). */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $this->leave = $this->leave?->fresh(['user']);

        return $this->leave !== null && match ($this->kind) {
            'submitted' => $this->leave->status === 'pending',
            'proof_added' => in_array($this->leave->status, ['pending', 'approved'], true),
            'decided' => in_array($this->leave->status, ['approved', 'rejected'], true),
            default => false,
        };
    }

    public function toMail(object $notifiable): MailMessage
    {
        $l = $this->leave;
        [$subject, $intro] = $this->text();

        $mail = (new MailMessage)->subject(config('app.name').': '.$subject);
        // Approved: the signed leave form as a PDF (R15). A PDF problem never stops the email.
        if ($this->kind === 'decided' && $l->status === 'approved' && ($pdf = self::formPdf($l))) {
            $mail->attachData($pdf, 'leave-form-'.$l->start_date->format('Y-m-d').'.pdf', ['mime' => 'application/pdf']);
        }

        return $mail->markdown('mail.leave', [
            'greeting' => $notifiable instanceof AnonymousNotifiable ? 'Hello,' : 'Hello '.$notifiable->name.',',
            'intro' => $intro,
            'leave' => $l,
            'type' => LeaveType::labels()[$l->type] ?? ucfirst($l->type),
            // Working days only (weekends and public holidays are not counted), as saved when the leave was made.
            'workingDays' => $l->days ?? app(\App\Services\LeaveService::class)->workingDays($l->user, $l->start_date, $l->end_date),
            'showEmployee' => $this->kind !== 'decided', // HR emails: submitted, proof_added
            'decisionReason' => $this->kind === 'decided' ? $l->decision_reason : null,
            'proofs' => count($l->attachments ?? []),
            'actionText' => match ($this->kind) { 'submitted' => 'Review the request', 'proof_added' => 'See the document', default => 'View the form' },
            // Needs login: the form page lets the employee, HR and Super Admin in (and HR signs there).
            'url' => route('leaves.form', $l, true),
        ]);
    }

    /** The leave form (leaves/form-pdf) as PDF bytes, or null when it cannot be made. */
    public static function formPdf(Leave $leave): ?string
    {
        try {
            $leave->loadMissing('user.department', 'approver', 'keyHolder');

            return \Barryvdh\DomPDF\Facade\Pdf::loadView('leaves.form-pdf', [
                'leave' => $leave,
                'typeLabels' => LeaveType::labels(),
                'balance' => app(\App\Services\LeaveService::class)->balance($leave->user, (int) $leave->start_date->year),
            ])->setPaper('a4')->output();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => 'leave_'.$this->kind, 'message' => $this->text()[0], 'leave_id' => $this->leave?->id];
    }

    private function text(): array
    {
        $name = $this->leave?->user?->name;

        return match (true) {
            $this->kind === 'submitted' => ["New leave request from {$name}", "{$name} asked for leave. Please open the request, check the proof and approve or reject it."],
            $this->kind === 'proof_added' => ["Document added by {$name}", "{$name} added a document (e.g. the MC) to their leave. Open the form to see it."],
            $this->leave?->status === 'approved' && $this->leave->missingProof()
                => ['Leave approved', 'Your leave request was approved. Please add your document (e.g. the MC) from My leave: tap "Add document" on this leave.'],
            $this->leave?->status === 'approved' => ['Leave approved', 'Your leave request was approved.'],
            $this->leave?->status === 'rejected' => ['Leave rejected', 'Sorry, your leave request was rejected.'],
            default => ['Leave update', ''],
        };
    }
}
