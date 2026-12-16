<?php

namespace App\Mail\Concerns;

use App\Models\MailDelivery;

/**
 * Records each send attempt of a queued mailable on its mail_deliveries row (MailDelivery::queue sets deliveryId):
 * sent, retrying (with the SMTP error; the queue tries again) or, after the last try, failed. The queue's own
 * failed_jobs row is still written as before.
 */
trait TracksDelivery
{
    public ?int $deliveryId = null;

    /** Seconds between tries: a short SMTP hiccup is retried, a hard rejection ends in "failed" after the last try. */
    public array $backoff = [60, 300];

    public function send($mailer)
    {
        try {
            $sent = parent::send($mailer);
            MailDelivery::mark($this->deliveryId, 'sent', null, $this->subject);

            return $sent;
        } catch (\Throwable $e) {
            MailDelivery::mark($this->deliveryId, 'retrying', $e->getMessage(), $this->subject);
            throw $e;
        }
    }

    /** Called by the queue after the last try. */
    public function failed(\Throwable $e): void
    {
        MailDelivery::mark($this->deliveryId, 'failed', $e->getMessage());
    }
}
