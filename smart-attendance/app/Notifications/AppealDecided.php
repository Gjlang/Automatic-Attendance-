<?php

namespace App\Notifications;

use App\Notifications\Contracts\TextMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the employee HR decided their appeal: always in-app (database), plus email when the address is valid.
 * Queued: each channel is its own job, so a broken mailbox never stops the in-app message or HR's decision.
 * Plain values only (date, scan type and time, decision, HR comment): never scores, photos or locations.
 */
class AppealDecided extends Notification implements ShouldQueue, TextMessage
{
    use Queueable;

    /** @param  array{correction_request_id:int, work_date:string, scan:string, time:string, status:string, decision_reason:?string}  $appeal */
    public function __construct(public array $appeal) {}

    public function via(object $notifiable): array
    {
        return filter_var($notifiable->email ?? null, FILTER_VALIDATE_EMAIL) ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(config('app.name').': appeal '.$this->appeal['status'].(method_exists($notifiable, 'label') ? ' - '.$notifiable->label() : ''))
            ->line($this->sentence())
            ->line('HR comment: '.$this->appeal['decision_reason'])
            ->action('View my attendance', route('attendance.mine', ['month' => substr($this->appeal['work_date'], 0, 7)]));
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => 'appeal'] + $this->appeal;
    }

    public function toText(object $notifiable): string
    {
        return $this->sentence().' HR comment: '.$this->appeal['decision_reason'];
    }

    private function sentence(): string
    {
        return sprintf('Your appeal for the %s at %s on %s was %s.',
            $this->appeal['scan'], $this->appeal['time'], $this->appeal['work_date'], $this->appeal['status']);
    }
}
