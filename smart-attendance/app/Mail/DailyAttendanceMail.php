<?php

namespace App\Mail;

use App\Mail\Concerns\TracksDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Mon-Fri 09:10 attendance email with the month Excel (reports:daily-attendance). No file is written to disk. */
class DailyAttendanceMail extends Mailable implements ShouldQueue
{
    use Queueable, TracksDelivery;

    public int $tries = 3;

    public function __construct(public array $report) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Attendance '.$this->report['date'].' (at '.$this->report['at'].')');
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.daily-attendance', with: ['r' => $this->report]);
    }

    public function attachments(): array
    {
        return [Attachment::fromData(fn () => base64_decode($this->report['attachment']), $this->report['filename'])
            ->withMime('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')];
    }
}
