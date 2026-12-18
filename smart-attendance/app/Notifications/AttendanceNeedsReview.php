<?php

namespace App\Notifications;

use App\Notifications\Contracts\TextMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells HR that scans are waiting for review. Holds plain values only (built by AttendanceAlertService::line()):
 * employee name and ID, date, time, status and a link. Never photos, templates, scores or coordinates.
 */
class AttendanceNeedsReview extends Notification implements ShouldQueue, TextMessage
{
    use Queueable;

    /** @param  list<array{name: ?string, employee_id: ?string, date: string, time: string, status: string}>  $lines */
    public function __construct(public array $lines, public string $url, public bool $digest = false) {}

    public function via(object $notifiable): array
    {
        return config('attendance.notifications.channels');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(config('app.name').': '.$this->title())
            ->line($this->digest ? 'These scans from today are waiting for review:' : 'A scan is waiting for review:');
        foreach ($this->lines as $line) {
            $mail->line($this->format($line));
        }

        return $mail->action('Open the review queue', $this->url);
    }

    public function toArray(object $notifiable): array
    {
        return ['title' => $this->title(), 'lines' => $this->lines, 'url' => $this->url];
    }

    public function toText(object $notifiable): string
    {
        return $this->title()."\n".implode("\n", array_map(fn ($l) => $this->format($l), $this->lines))."\n".$this->url;
    }

    private function title(): string
    {
        $n = count($this->lines);

        return $this->digest ? "Attendance digest: {$n} scan(s) need review" : 'Attendance scan needs review';
    }

    private function format(array $l): string
    {
        return sprintf('%s - %s %s - %s', \App\Models\User::labelOf($l['employee_id'] ?? null, $l['name'] ?? '?'), $l['date'], $l['time'], $l['status']);
    }
}
