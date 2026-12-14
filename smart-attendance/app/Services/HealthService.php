<?php

namespace App\Services;

use App\Services\Face\FaceVerifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Health of the pieces attendance depends on. Used by /health and attendance:check-services. */
class HealthService
{
    /** @return array{status: string, checks: array<string, bool>} */
    public function check(): array
    {
        $checks = [
            'database' => $this->safely(fn () => DB::select('select 1') !== null),
            'storage' => $this->safely(function () {
                $disk = Storage::disk(config('attendance.face.disk'));
                $disk->put('health/probe', (string) now()->getTimestamp());

                return $disk->exists('health/probe');
            }),
            'face_service' => $this->safely(fn () => (bool) app(FaceVerifier::class)->health()['ok']),
            'queue' => $this->safely(fn () => DB::table('failed_jobs')->where('failed_at', '>=', now()->subHour())->count() === 0),
            // Emails waiting over 10 minutes: the every-minute cron (queue:work) is not running.
            'queue_running' => $this->safely(fn () => ! $this->queueStuck()),
        ];

        return ['status' => in_array(false, $checks, true) ? 'degraded' : 'ok', 'checks' => $checks];
    }

    /** A job that could have run 10+ minutes ago and was never picked up. */
    public function queueStuck(): bool
    {
        return DB::table('jobs')->whereNull('reserved_at')->where('available_at', '<', now()->subMinutes(10)->getTimestamp())->exists();
    }

    private function safely(callable $check): bool
    {
        try {
            return (bool) $check();
        } catch (\Throwable) {
            return false;
        }
    }
}
