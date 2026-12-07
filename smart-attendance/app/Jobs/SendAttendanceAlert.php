<?php

namespace App\Jobs;

use App\Models\AttendanceAlert;
use App\Services\AttendanceAlertService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Instant-mode HR alert for one attempt. A failure here never touches the scan (it already finished). */
class SendAttendanceAlert implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $alertId) {}

    public function handle(AttendanceAlertService $alerts): void
    {
        $alert = AttendanceAlert::with(['attempt', 'user'])->find($this->alertId);
        if ($alert) {
            $alerts->deliver($alert);
        }
    }

    public function backoff(): array
    {
        return [60, 300];
    }
}
