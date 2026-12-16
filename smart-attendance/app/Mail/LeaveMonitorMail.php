<?php

namespace App\Mail;

use App\Mail\Concerns\TracksDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Monday 09:00 leave monitor (reports:weekly-leave). */
class LeaveMonitorMail extends Mailable implements ShouldQueue
{
    use Queueable, TracksDelivery;

    public int $tries = 3;

    public function __construct(public array $report) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Leave monitor, week of '.$this->report['week']);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.leave-monitor', with: ['r' => $this->report]);
    }
}
