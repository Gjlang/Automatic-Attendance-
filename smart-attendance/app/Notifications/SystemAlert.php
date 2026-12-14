<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Operational alert for Super Admins (face service down / back, failed queue job). Never contains personal data. */
class SystemAlert extends Notification
{
    public function __construct(public string $title, public string $body) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail']; // in-app first: still recorded when the mail server is the problem
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject(config('app.name').' alert: '.$this->title)->line($this->body);
    }

    public function toArray(object $notifiable): array
    {
        return ['title' => $this->title, 'body' => $this->body];
    }
}
