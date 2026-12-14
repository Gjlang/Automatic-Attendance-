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
 * with a link to the review page; the proof files are never attached), decided (to the employee: approved or rejected
 * with the reason). Same look as the loan emails (markdown mail, panel, one button).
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
            'decided' => in_array($this->leave->status, ['approved', 'rejected'], true),
            default => false,
        };
    }

    public function toMail(object $notifiable): MailMessage
    {
        $l = $this->leave;
        [$subject, $intro] = $this->text();

        return (new MailMessage)->subject(config('app.name').': '.$subject)->markdown('mail.leave', [
            'greeting' => $notifiable instanceof AnonymousNotifiable ? 'Hello,' : 'Hello '.$notifiable->name.',',
            'intro' => $intro,
            'leave' => $l,
            'type' => LeaveType::labels()[$l->type] ?? ucfirst($l->type),
            // Working days only (weekends and public holidays are not counted), as saved when the leave was made.
            'workingDays' => $l->days ?? app(\App\Services\LeaveService::class)->workingDays($l->user, $l->start_date, $l->end_date),
            'showEmployee' => $this->kind === 'submitted',
            'decisionReason' => $this->kind === 'decided' ? $l->decision_reason : null,
            'proofs' => count($l->attachments ?? []),
            'actionText' => $this->kind === 'submitted' ? 'Review the request' : 'View the form',
            // Needs login: the form page lets the employee, HR and Super Admin in (and HR signs there).
            'url' => route('leaves.form', $l, true),
        ]);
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
            $this->leave?->status === 'approved' => ['Leave approved', 'Your leave request was approved.'],
            $this->leave?->status === 'rejected' => ['Leave rejected', 'Sorry, your leave request was rejected.'],
            default => ['Leave update', ''],
        };
    }
}
