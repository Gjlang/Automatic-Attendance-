<?php

namespace App\Services;

use App\Models\EmployeeSchedule;
use App\Models\SecurityLog;
use App\Models\TrustedDevice;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeService
{
    /** Add a schedule period. An open period that starts earlier is closed the day before the new one. */
    public function assignSchedule(User $user, int $scheduleId, string $from, ?string $to, string $reason): EmployeeSchedule
    {
        return DB::transaction(function () use ($user, $scheduleId, $from, $to, $reason) {
            $open = $user->scheduleHistory()->whereNull('effective_to')->whereDate('effective_from', '<', $from)->get();
            foreach ($open as $period) {
                $period->update(['effective_to' => Carbon::parse($from)->subDay()->toDateString()]);
            }

            $period = $user->scheduleHistory()->create([
                'work_schedule_id' => $scheduleId,
                'effective_from' => $from,
                'effective_to' => $to,
            ]);

            ActivityLogger::audit('employee.schedule_assigned', $user, null, [
                'work_schedule_id' => $scheduleId, 'effective_from' => $from, 'effective_to' => $to,
                'closed_periods' => $open->pluck('id')->all(),
            ], $reason);

            return $period;
        });
    }

    public function revokeDevice(TrustedDevice $device, string $reason): void
    {
        if ($device->revoked_at) {
            throw ValidationException::withMessages(['reason' => 'This device is already revoked.']);
        }

        $device->update(['revoked_at' => now()]);

        SecurityLog::record('device_revoked', $device->user, details: ['device_id' => $device->id, 'by' => auth()->id()]);
        ActivityLogger::audit('device.revoked', $device, ['revoked_at' => null], [
            'revoked_at' => $device->revoked_at->toDateTimeString(), 'user_id' => $device->user_id,
        ], $reason);
    }
}
