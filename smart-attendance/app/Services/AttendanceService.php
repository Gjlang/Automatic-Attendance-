<?php

namespace App\Services;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\Setting;
use App\Models\TrustedDevice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Same-day morning/evening flow (spec section 4.3).
 *
 *  - no open day            -> mode "checkin"
 *  - open day               -> mode "checkout" (asks to confirm if scanned within min_work_minutes)
 *  - day already closed     -> mode "done" (check-out time can be updated within the update window)
 *
 * Phase 2 only records time + device. GPS, face and liveness checks are added in Phases 3-5 and
 * plug in where "verification" is marked below.
 */
class AttendanceService
{
    // ---------- nonce (replay protection) ----------

    public function issueNonce(): string
    {
        $value = Str::random(40);
        session(['attendance_nonce' => [
            'value' => $value,
            'expires_at' => now()->addMinutes((int) Setting::get('nonce_ttl_minutes', 2))->timestamp,
        ]]);

        return $value;
    }

    protected function nonceValid(?string $given): bool
    {
        $stored = session('attendance_nonce');

        return $given
            && is_array($stored)
            && hash_equals((string) $stored['value'], $given)
            && now()->timestamp <= (int) $stored['expires_at'];
    }

    // ---------- state ----------

    public function state(User $user): array
    {
        $this->closeStaleDays($user);

        $open = AttendanceDay::where('user_id', $user->id)
            ->where('status', 'open')
            ->latest('opened_at')
            ->first();

        if ($open) {
            $minutes = abs($open->opened_at->diffInMinutes(now()));

            return [
                'mode' => 'checkout',
                'day' => $open,
                'needs_confirm' => $minutes < (int) Setting::get('min_work_minutes'),
            ];
        }

        $closedToday = AttendanceDay::where('user_id', $user->id)
            ->whereDate('work_date', today())
            ->where('status', 'closed')
            ->latest('closed_at')
            ->first();

        if ($closedToday) {
            $window = (int) Setting::get('checkout_update_window_minutes');
            $canUpdate = $closedToday->closed_at
                && abs($closedToday->closed_at->diffInMinutes(now())) <= $window;

            return ['mode' => 'done', 'day' => $closedToday, 'can_update' => $canUpdate];
        }

        return ['mode' => 'checkin'];
    }

    /** A day left open longer than max_open_hours becomes "missing_checkout" (goes to HR review later). */
    protected function closeStaleDays(User $user): void
    {
        $limit = now()->subHours((int) Setting::get('max_open_hours'));

        AttendanceDay::where('user_id', $user->id)
            ->where('status', 'open')
            ->where('opened_at', '<', $limit)
            ->get()
            ->each(function (AttendanceDay $day) {
                $day->update(['status' => 'missing_checkout']);
                ActivityLogger::audit(
                    'attendance.day_missing_checkout',
                    $day,
                    ['status' => 'open'],
                    ['status' => 'missing_checkout'],
                    'No check-out within the maximum open hours'
                );
            });
    }

    // ---------- scan ----------

    /**
     * @return array{ok:bool, kind:string, message:string, device_token:?string}
     */
    public function submit(User $user, Request $request): array
    {
        if (! $this->nonceValid($request->input('nonce'))) {
            return $this->result(false, 'error', 'This page expired. Please scan again.');
        }

        $state = $this->state($user);
        $action = $request->input('action', 'scan');

        if ($state['mode'] === 'checkout' && $state['needs_confirm'] && ! $request->boolean('confirm')) {
            return $this->result(false, 'confirm', 'You checked in only a few minutes ago. Tick the box to confirm you are leaving.');
        }

        if ($state['mode'] === 'done' && ! ($action === 'update' && $state['can_update'])) {
            return $this->result(
                false,
                'info',
                'You already checked out at '.$state['day']->closed_at->format('H:i').'.'
            );
        }

        session()->forget('attendance_nonce');

        return DB::transaction(function () use ($user, $request, $state) {
            [$device, $newToken, $flagNewDevice] = $this->resolveDevice($user, $request);

            $type = $state['mode'] === 'checkin' ? 'in' : 'out';

            $attempt = AttendanceAttempt::create([
                'user_id' => $user->id,
                'trusted_device_id' => $device->id,
                'nonce' => substr((string) $request->input('nonce'), 0, 64),
                'type' => $type,
                'started_at' => now(),
                'finished_at' => now(),
                'ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'device_time' => $this->parseDeviceTime($request->input('device_time')),
                'server_time' => now(),
                'flags' => [
                    'new_device' => $flagNewDevice,
                    // Phases 3-5 replace this with real GPS / face / liveness results.
                    'verification' => 'not_enabled_yet',
                ],
            ]);

            $message = $state['mode'] === 'checkin'
                ? $this->checkIn($user, $attempt, $device, $flagNewDevice)
                : $this->checkOut($user, $attempt, $state['day'], $flagNewDevice, $state['mode'] === 'done');

            return $this->result(true, 'success', $message, $newToken);
        });
    }

    protected function checkIn(User $user, AttendanceAttempt $attempt, TrustedDevice $device, bool $flagNewDevice): string
    {
        $schedule = $user->schedule(today());
        $status = 'present_on_time';
        $expectedEnd = null;

        if ($schedule) {
            $lateAfter = now()->setTimeFromTimeString($schedule->start_time)->addMinutes((int) $schedule->grace_minutes);
            if (now()->gt($lateAfter)) {
                $status = 'present_late';
            }

            $expectedEnd = now()->setTimeFromTimeString($schedule->end_time);
            if ($expectedEnd->lte(now()->setTimeFromTimeString($schedule->start_time))) {
                $expectedEnd->addDay(); // overnight schedule
            }
        }

        $day = AttendanceDay::create([
            'user_id' => $user->id,
            'work_date' => today(),
            'opened_at' => now(),
            'trusted_device_id' => $device->id,
            'expected_end_at' => $expectedEnd,
            'status' => 'open',
        ]);

        $record = $this->makeRecord($user, $day, $attempt, 'in', $status, $flagNewDevice);
        $day->update(['check_in_record_id' => $record->id]);
        $attempt->update(['final_result' => $status]);

        return 'Checked in at '.now()->format('H:i').($status === 'present_late' ? ' (late).' : ' (on time).');
    }

    protected function checkOut(User $user, AttendanceAttempt $attempt, AttendanceDay $day, bool $flagNewDevice, bool $isUpdate): string
    {
        $status = ($day->expected_end_at && now()->lt($day->expected_end_at))
            ? 'early_departure'
            : 'checked_out';

        $oldOutId = $day->check_out_record_id;
        $oldClosedAt = $day->closed_at;

        $record = $this->makeRecord($user, $day, $attempt, 'out', $status, $flagNewDevice);

        if ($oldOutId) {
            AttendanceRecord::whereKey($oldOutId)->update(['superseded_at' => now()]);
        }

        $day->update([
            'check_out_record_id' => $record->id,
            'closed_at' => now(),
            'total_minutes' => abs($day->opened_at->diffInMinutes(now())),
            'status' => 'closed',
        ]);

        $attempt->update(['final_result' => $status]);

        if ($isUpdate) {
            ActivityLogger::audit(
                'attendance.checkout_updated',
                $day,
                ['closed_at' => $oldClosedAt?->toDateTimeString()],
                ['closed_at' => now()->toDateTimeString()],
                'Employee updated check-out inside the update window'
            );
        }

        return 'Checked out at '.now()->format('H:i').($status === 'early_departure' ? ' (early departure).' : '.')
            .' Worked '.intdiv(abs($day->opened_at->diffInMinutes(now())), 60).'h '.(abs($day->opened_at->diffInMinutes(now())) % 60).'m.';
    }

    protected function makeRecord(User $user, AttendanceDay $day, AttendanceAttempt $attempt, string $type, string $status, bool $flagNewDevice): AttendanceRecord
    {
        return AttendanceRecord::create([
            'user_id' => $user->id,
            'attendance_day_id' => $day->id,
            'attempt_id' => $attempt->id,
            'type' => $type,
            'server_time' => now(),
            'status' => $status,
            'source' => 'auto',
            'needs_review' => $flagNewDevice,
            'review_reason' => $flagNewDevice ? 'New device' : null,
        ]);
    }

    // ---------- trusted device ----------

    /** @return array{0:TrustedDevice,1:?string,2:bool} device, new cookie token (if issued), flag as new device */
    protected function resolveDevice(User $user, Request $request): array
    {
        $token = $request->cookie(config('attendance.device_cookie'));

        if ($token) {
            $device = TrustedDevice::where('user_id', $user->id)
                ->where('device_token_hash', hash('sha256', $token))
                ->whereNull('revoked_at')
                ->first();

            if ($device) {
                $device->update(['last_seen_at' => now()]);

                return [$device, null, false];
            }
        }

        // The very first device an employee ever uses is trusted silently.
        // Any later new device is trusted too but flagged for HR.
        $hadDevices = TrustedDevice::where('user_id', $user->id)->whereNull('revoked_at')->exists();
        $newToken = Str::random(64);

        $device = TrustedDevice::create([
            'user_id' => $user->id,
            'device_token_hash' => hash('sha256', $newToken),
            'label' => Str::limit((string) $request->userAgent(), 120, ''),
            'first_seen_at' => now(),
            'last_seen_at' => now(),
        ]);

        return [$device, $newToken, $hadDevices];
    }

    protected function parseDeviceTime(?string $value): ?Carbon
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function result(bool $ok, string $kind, string $message, ?string $deviceToken = null): array
    {
        return ['ok' => $ok, 'kind' => $kind, 'message' => $message, 'device_token' => $deviceToken];
    }
}
