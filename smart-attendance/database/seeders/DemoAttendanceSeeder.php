<?php

namespace Database\Seeders;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\Leave;
use App\Models\User;
use Carbon\CarbonPeriod;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Local demo data for the dashboard: employees in every status today, plus the last 3 weeks of history.
 * Never runs outside local/testing (called from DatabaseSeeder only there).
 */
class DemoAttendanceSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            return;
        }

        $ops = Department::firstOrCreate(['name' => 'Operations']);
        $general = Department::firstOrCreate(['name' => 'General']);
        $today = today();

        // name => today's scenario
        $people = [
            'Aisha Rahman' => 'present', 'Bala Krishnan' => 'late', 'Chen Wei' => 'checked_out', 'Dina Lim' => 'rejected_face',
            'Ehsan Ali' => 'leave', 'Farah Aziz' => 'holiday', 'Gopal Nair' => 'none', 'Hana Yusof' => 'pending_gps',
            'Ivan Tan' => 'flagged_device', 'Julia Ong' => 'rejected_gps',
        ];

        $i = 10;
        foreach ($people as $name => $scenario) {
            $user = User::firstOrNew(['email' => strtolower(explode(' ', $name)[0]).'@example.com']);
            $user->fill(['name' => $name, 'password' => 'password', 'employee_id' => 'EMP0'.$i++, 'status' => 'active',
                'department_id' => $scenario === 'holiday' ? $ops->id : $general->id]);
            $user->email_verified_at ??= now();
            $user->must_change_password = true;
            $user->save();
            $user->syncRoles(['Employee']);

            if (AttendanceDay::where('user_id', $user->id)->exists()) {
                continue; // already seeded
            }

            // History: last 21 days, mostly on time, some late, one absent.
            foreach (CarbonPeriod::create($today->copy()->subDays(21), $today->copy()->subDay()) as $date) {
                if ($date->isWeekend()) {
                    continue;
                }
                $roll = crc32($name.$date->toDateString()) % 10;
                if ($roll === 0) {
                    AttendanceDay::create(['user_id' => $user->id, 'work_date' => $date, 'status' => 'no_scan', 'day_status' => 'absent']);
                } else {
                    $this->scan($user, $date, $roll < 3 ? '09:'.(15 + $roll * 7) : '08:'.(40 + $roll), '18:0'.$roll, $roll < 3 ? 'late' : 'present');
                }
            }

            match ($scenario) {
                'present' => $this->scan($user, $today, '08:50'),
                'late' => $this->scan($user, $today, '09:35', null, 'late'),
                'checked_out' => $this->scan($user, $today, '08:45', '17:58'),
                'rejected_face' => $this->scan($user, $today, '08:52', null, 'pending_review', ['face_result' => 'rejected_face_mismatch', 'face_score' => 0.21], 'rejected', 'Face does not match the registered face (score 0.21)'),
                'pending_gps' => $this->scan($user, $today, '08:58', null, 'pending_review', ['location_result' => 'pending_low_accuracy', 'accuracy_m' => 38], 'pending_verification', 'GPS accuracy too low after 3 tries (38 m)'),
                'rejected_gps' => $this->scan($user, $today, '08:40', null, 'pending_review', ['location_result' => 'rejected_outside_radius', 'distance_m' => 230], 'rejected', 'Outside office radius: 230 m away (limit 5 m)'),
                'flagged_device' => $this->scan($user, $today, '08:57', null, 'present', ['flags' => ['new_device' => true]], 'present_on_time', 'New device'),
                'leave' => Leave::firstOrCreate(['user_id' => $user->id, 'start_date' => $today->toDateString()],
                    ['type' => 'annual', 'end_date' => $today->copy()->addDay()->toDateString(), 'status' => 'approved']),
                default => null,
            };
        }

        Holiday::firstOrCreate(['date' => $today->toDateString(), 'department_id' => $ops->id], ['name' => 'Operations family day']);
    }

    private function scan(User $user, Carbon $date, string $in, ?string $out = null, string $dayStatus = 'present', array $attempt = [], ?string $recordStatus = null, ?string $reason = null): void
    {
        $at = fn (string $hm) => Carbon::parse($date->toDateString().' '.$hm);
        $inStatus = $recordStatus ?? ($dayStatus === 'late' ? 'present_late' : 'present_on_time');

        $day = AttendanceDay::create(['user_id' => $user->id, 'work_date' => $date, 'opened_at' => $at($in),
            'expected_end_at' => $at('18:00'), 'status' => $inStatus === 'rejected' ? 'unverified' : 'open', 'day_status' => $dayStatus]);
        $a = AttendanceAttempt::create($attempt + [
            'user_id' => $user->id, 'nonce' => 'demo', 'type' => 'in', 'server_time' => $at($in),
            'final_result' => $attempt['face_result'] ?? $attempt['location_result'] ?? $inStatus,
            'location_result' => 'location_verified', 'distance_m' => 2.1, 'accuracy_m' => 6,
            'face_result' => 'face_verified', 'face_score' => 0.86, 'liveness_result' => 'liveness_passed', 'liveness_score' => 0.9,
        ]);
        $a->gpsReadings()->create(['latitude' => 3.139, 'longitude' => 101.6869, 'accuracy_m' => $a->accuracy_m, 'distance_m' => $a->distance_m, 'created_at' => $at($in)]);
        $record = AttendanceRecord::create(['user_id' => $user->id, 'attendance_day_id' => $day->id, 'attempt_id' => $a->id, 'type' => 'in',
            'server_time' => $at($in), 'status' => $inStatus, 'needs_review' => $reason !== null, 'review_reason' => $reason]);
        $day->update(['check_in_record_id' => $record->id]);

        if ($out) {
            $oa = AttendanceAttempt::create(['user_id' => $user->id, 'nonce' => 'demo', 'type' => 'out', 'server_time' => $at($out),
                'final_result' => 'checked_out', 'location_result' => 'location_verified', 'face_result' => 'face_verified', 'liveness_result' => 'not_required']);
            $o = AttendanceRecord::create(['user_id' => $user->id, 'attendance_day_id' => $day->id, 'attempt_id' => $oa->id, 'type' => 'out',
                'server_time' => $at($out), 'status' => $at($out)->lt($at('18:00')) ? 'early_departure' : 'checked_out']);
            $day->update(['check_out_record_id' => $o->id, 'closed_at' => $at($out), 'status' => 'closed',
                'total_minutes' => (int) $at($in)->diffInMinutes($at($out))]);
        }
    }
}
