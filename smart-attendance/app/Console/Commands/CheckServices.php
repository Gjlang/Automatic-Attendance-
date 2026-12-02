<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Notifications\SystemAlert;
use App\Services\HealthService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/** Every 5 minutes: alerts Super Admins once when the face service goes down, and once when it is back. */
class CheckServices extends Command
{
    protected $signature = 'attendance:check-services';

    protected $description = 'Check the face service and alert Super Admins on outage / recovery.';

    public function handle(HealthService $health): int
    {
        $up = $health->check()['checks']['face_service'];
        $wasUp = Cache::get('health.face_service_up', true);

        if ($up !== $wasUp) {
            Notification::send(User::permission('manage-settings')->where('status', 'active')->get(), new SystemAlert(
                $up ? 'Face service is back' : 'Face service is down',
                $up ? 'Face checks work again. Pending scans are re-checked automatically.'
                    : 'Scans are accepted as "pending" and re-checked when the service returns. Nobody is marked absent because of this.'
            ));
        }
        Cache::forever('health.face_service_up', $up);
        $this->line('Face service: '.($up ? 'up' : 'DOWN'));

        return self::SUCCESS;
    }
}
