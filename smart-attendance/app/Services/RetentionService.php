<?php

namespace App\Services;

use App\Models\AttendanceAttempt;
use App\Models\AttendanceDay;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\CorrectionRequest;
use App\Models\Export;
use App\Models\FaceProfile;
use App\Models\FaceVerification;
use App\Models\GpsReading;
use App\Models\Leave;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Retention (privacy:purge) and the leaver process.
 *
 * Never touched: anything of an employee on legal hold, attempts / days with a record waiting for HR review, and
 * days with a pending correction request. Log rows are append-only for the application; this service is the one
 * sanctioned exception, because the retention rules themselves require deleting old personal data.
 */
class RetentionService
{
    /** @return array<string,int> what was (or, with $dryRun, would be) purged */
    public function purge(bool $dryRun = false): array
    {
        $held = User::where('legal_hold', true)->pluck('id');
        $protectedAttempts = AttendanceRecord::where('needs_review', true)->whereNull('reviewed_at')->whereNotNull('attempt_id')->pluck('attempt_id');
        $protectedDays = $this->protectedDays($held);
        $cutoff = fn (string $key) => now()->subDays((int) Setting::get($key));
        $attemptOk = fn ($q) => $q->whereNotIn('attendance_attempts.id', $protectedAttempts)->whereNotIn('attendance_attempts.user_id', $held);

        $counts = [];

        // 1. Daily selfies (files only; the result row stays for the logs).
        $selfies = FaceVerification::whereNotNull('selfie_path')->where('created_at', '<', $cutoff('retention_selfie_days'))
            ->whereHas('attempt', $attemptOk)->get(['id', 'selfie_path', 'frame_paths']);
        $counts['selfies'] = $selfies->count();
        if (! $dryRun) {
            $this->deleteSelfieFiles($selfies);
        }

        // 2. Raw GPS readings.
        $gps = GpsReading::where('created_at', '<', $cutoff('retention_gps_days'))->whereHas('attempt', $attemptOk);
        $counts['gps_readings'] = (clone $gps)->count();
        if (! $dryRun) {
            DB::table('gps_readings')->whereIn('id', $gps->pluck('id'))->delete();
        }

        // 3. Verification attempts (their face / liveness / GPS rows go with them).
        $attempts = AttendanceAttempt::where('server_time', '<', $cutoff('retention_attempt_days'))->where($attemptOk);
        $counts['attempts'] = (clone $attempts)->count();
        if (! $dryRun) {
            $ids = $attempts->pluck('id');
            $this->deleteSelfieFiles(FaceVerification::whereIn('attempt_id', $ids)->whereNotNull('selfie_path')->get(['id', 'selfie_path', 'frame_paths']));
            DB::table('attendance_attempts')->whereIn('id', $ids)->delete();
        }

        // 4. Attendance days and their records.
        $days = AttendanceDay::where('work_date', '<', $cutoff('retention_attendance_days')->toDateString())
            ->whereNotIn('id', $protectedDays)->whereNotIn('user_id', $held);
        $counts['attendance_days'] = (clone $days)->count();
        if (! $dryRun) {
            DB::table('attendance_days')->whereIn('id', $days->pluck('id'))->delete();
        }

        // 5. Audit log.
        $audit = AuditLog::where('created_at', '<', $cutoff('retention_audit_days'));
        $counts['audit_logs'] = (clone $audit)->count();
        if (! $dryRun) {
            DB::table('audit_logs')->whereIn('id', $audit->pluck('id'))->delete();
        }

        // 6. Templates + registration photos that HR replaced long enough ago.
        $replaced = FaceProfile::whereNotNull('replaced_at')->whereNull('deleted_at')
            ->where('replaced_at', '<', $cutoff('retention_replaced_biometric_days'))->whereNotIn('user_id', $held)->get();
        $counts['replaced_face_profiles'] = $replaced->count();
        if (! $dryRun) {
            $replaced->each(fn ($p) => $this->wipeProfile($p, 'retention: replaced profile'));
        }

        // 7. Leavers: all face data once the waiting period after deactivation is over.
        $leavers = User::whereNotNull('biometric_delete_after')->where('biometric_delete_after', '<', now())
            ->whereNull('biometric_deleted_at')->where('legal_hold', false)->get();
        $counts['leavers_biometrics'] = $leavers->count();
        if (! $dryRun) {
            $leavers->each(fn ($u) => $this->wipeBiometrics($u, 'leaver retention period ended'));
        }

        // 8. Leave proof files (often medical): the files go, the leave and its signed form stay.
        $proofs = Leave::whereNotNull('attachments')->whereDate('end_date', '<', $cutoff('retention_leave_proof_days'))
            ->whereNotIn('user_id', $held)->get(['id', 'attachments']);
        $counts['leave_proofs'] = $proofs->count();
        if (! $dryRun) {
            foreach ($proofs as $leave) {
                Storage::disk(LeaveService::PROOF_DISK)->delete(array_column($leave->attachments ?? [], 'path'));
                $leave->update(['attachments' => null]);
            }
        }

        // 9. Export files past their download window.
        $counts['export_files'] = Export::whereIn('status', ['ready', 'failed'])->where('expires_at', '<', now())->count();
        if (! $dryRun) {
            app(ExportService::class)->prune();
        }

        if (! $dryRun) {
            ActivityLogger::audit('privacy.purge', null, null, $counts + ['legal_holds_skipped' => $held->count()], 'Scheduled retention purge');
        }

        return $counts;
    }

    /** Super Admin "delete now" (reason required). Refused while the employee is on legal hold. */
    public function deleteBiometricsNow(User $user, string $reason): void
    {
        if ($user->legal_hold) {
            throw ValidationException::withMessages(['reason' => 'This employee is on legal hold. Lift the hold first.']);
        }

        $this->wipeBiometrics($user, $reason);
        ActivityLogger::audit('face.biometrics_deleted', $user, null, ['biometric_deleted_at' => now()->toDateTimeString()], $reason);
    }

    public function setLegalHold(User $user, bool $hold, string $reason): void
    {
        $old = ['legal_hold' => $user->legal_hold];
        $user->forceFill(['legal_hold' => $hold, 'legal_hold_reason' => $hold ? $reason : null])->save();
        ActivityLogger::audit($hold ? 'privacy.legal_hold_set' : 'privacy.legal_hold_lifted', $user, $old, ['legal_hold' => $hold], $reason);
    }

    /** Templates, registration photos and every selfie file of $user. Attendance records stay (own retention rule). */
    private function wipeBiometrics(User $user, string $reason): void
    {
        DB::transaction(function () use ($user, $reason) {
            FaceProfile::where('user_id', $user->id)->whereNull('deleted_at')->get()->each(fn ($p) => $this->wipeProfile($p, $reason));
            $this->deleteSelfieFiles(FaceVerification::whereNotNull('selfie_path')
                ->whereHas('attempt', fn ($q) => $q->where('user_id', $user->id))->get(['id', 'selfie_path', 'frame_paths']));
            $user->forceFill(['face_registered_at' => null, 'biometric_deleted_at' => now()])->save();
        });
    }

    private function wipeProfile(FaceProfile $profile, string $reason): void
    {
        if ($profile->registration_photo_path) {
            Storage::disk(config('attendance.face.disk'))->delete($profile->registration_photo_path);
        }
        $profile->forceFill([
            'embedding_encrypted' => [],          // the template itself is gone; the row remains as a record of the deletion
            'registration_photo_path' => null,
            'deleted_at' => now(),
            'deleted_reason' => $reason,
        ])->save();
    }

    private function deleteSelfieFiles(Collection $verifications): void
    {
        $disk = Storage::disk(config('attendance.face.disk'));
        foreach ($verifications as $v) {
            $disk->delete(array_filter(array_merge([$v->selfie_path], (array) $v->frame_paths)));
        }
        DB::table('face_verifications')->whereIn('id', $verifications->pluck('id'))->update(['selfie_path' => null, 'frame_paths' => null]);
    }

    private function protectedDays(Collection $held): Collection
    {
        $reviewDays = AttendanceRecord::where('needs_review', true)->whereNull('reviewed_at')->pluck('attendance_day_id');
        $correctionDays = CorrectionRequest::where('status', 'pending')->get(['user_id', 'work_date'])
            ->flatMap(fn ($c) => AttendanceDay::where('user_id', $c->user_id)->whereDate('work_date', $c->work_date)->pluck('id'));

        return $reviewDays->merge($correctionDays)->merge(AttendanceDay::whereIn('user_id', $held)->pluck('id'))->unique()->values();
    }
}
