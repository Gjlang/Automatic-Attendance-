<?php

namespace App\Notifications;

use App\Models\CorrectionRequest;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells the employee HR decided their correction request (in-app list + email). */
class CorrectionDecided extends Notification
{
    public function __construct(public CorrectionRequest $request) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(config('app.name').': correction request '.$this->request->status.' - '.$notifiable->label())
            ->line('Your correction request for '.$this->request->work_date->format('d M Y').' was '.$this->request->status.'.')
            ->line('HR comment: '.$this->request->decision_reason)
            ->action('View my requests', route('corrections.index'));
    }

    public function toArray(object $notifiable): array
    {
        return [
            'correction_request_id' => $this->request->id,
            'work_date' => $this->request->work_date->toDateString(),
            'status' => $this->request->status,
            'decision_reason' => $this->request->decision_reason,
        ];
    }
}
