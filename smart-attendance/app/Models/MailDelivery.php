<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * One email to one recipient: queued -> sent, or retrying (an attempt failed, the queue tries again) -> failed (gave
 * up). error = the last SMTP / mail error text. kind = weekly_leave | daily_attendance | leave_hod | leave_management.
 */
class MailDelivery extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }

    /**
     * Queues $mail for one address with its own delivery row, so one bad address never blocks the others.
     * A mailable using TracksDelivery updates the row when the queue sends it.
     */
    public static function queue(string $kind, ?int $refId, string $email, Mailable $mail, ?string $note = null): self
    {
        $row = self::create(['kind' => $kind, 'ref_id' => $refId, 'email' => $email, 'status' => 'queued', 'note' => $note]);
        $mail->deliveryId = $row->id;
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            self::mark($row->id, 'failed', 'Not a valid email address; nothing sent.');

            return $row->refresh();
        }
        try {
            Mail::to($email)->queue($mail);
        } catch (\Throwable $e) {
            self::mark($row->id, 'failed', $e->getMessage());
            report($e);
        }

        return $row->refresh();
    }

    public static function mark(?int $id, string $status, ?string $error = null, ?string $subject = null): void
    {
        if (! $id) {
            return;
        }
        self::whereKey($id)->update(array_filter([
            'status' => $status,
            'error' => $error === null ? null : mb_substr($error, 0, 1000),
            'subject' => $subject,
            'sent_at' => $status === 'sent' ? now() : null,
            'attempts' => DB::raw('attempts + 1'),
            'updated_at' => now(),
        ], fn ($v) => $v !== null));
    }
}
