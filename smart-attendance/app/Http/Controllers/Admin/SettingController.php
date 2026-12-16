<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\ActivityLogger;
use App\Services\LoanService;
use App\Services\Face\FaceVerifier;
use Illuminate\Http\Request;

class SettingController extends Controller
{
    /** key => validation rule */
    protected function rules(): array
    {
        return [
            'checkout_verification_mode' => ['required', 'in:full,gps_and_face,gps_only'],
            'checkout_update_window_minutes' => ['required', 'integer', 'min:0', 'max:240'],
            'min_work_minutes' => ['required', 'integer', 'min:0', 'max:120'],
            'max_open_hours' => ['required', 'integer', 'min:1', 'max:48'],
            'nonce_ttl_minutes' => ['required', 'integer', 'min:1', 'max:30'],
            'office_latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'office_longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'gps_radius_m' => ['required', 'numeric', 'min:1', 'max:1000'],
            'gps_max_accuracy_m' => ['required', 'numeric', 'min:1', 'max:500'],
            'gps_max_attempts' => ['required', 'integer', 'min:1', 'max:10'],
            'face_match_threshold' => ['required', 'numeric', 'min:0.05', 'max:0.99'],
            'face_min_quality' => ['required', 'numeric', 'min:0', 'max:1'],
            'face_max_attempts' => ['required', 'integer', 'min:1', 'max:10'],
            'liveness_min_score' => ['required', 'numeric', 'min:0.05', 'max:0.99'],
            'liveness_borderline_margin' => ['required', 'numeric', 'min:0', 'max:0.5'],
            'liveness_challenge' => ['required', 'in:none,blink,turn_head'],
            'liveness_duplicate_days' => ['required', 'integer', 'min:1', 'max:365'],
            'retention_selfie_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'retention_gps_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'retention_attempt_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'retention_attendance_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'retention_audit_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'retention_leave_proof_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:3650'],
            'retention_replaced_biometric_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'leaver_biometric_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'notifications_mode' => ['sometimes', 'required', 'in:instant,daily_digest'],
            'notifications_recipient_role' => ['sometimes', 'required', 'string', \Illuminate\Validation\Rule::in($this->reviewerRoles())],
            'notifications_max_per_employee_per_day' => ['sometimes', 'required', 'integer', 'min:1', 'max:20'],
            'payroll_period_start_day' => ['sometimes', 'required', 'integer', 'min:1', 'max:28'],
            'payroll_overtime_threshold_minutes' => ['sometimes', 'required', 'integer', 'min:0', 'max:1440'],
            'payroll_overtime_multiplier' => ['sometimes', 'required', 'numeric', 'min:1', 'max:5'],
            'loan_approval_email_recipients' => ['sometimes', 'nullable', 'string', 'max:1000', $this->approverEmails(...)],
            'loan_review_link_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:30'],
            'loan_due_soon_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:14'],
            'loan_overdue_reminder_interval_days' => ['sometimes', 'required', 'integer', 'min:1', 'max:30'],
            'loan_overdue_reminder_max' => ['sometimes', 'required', 'integer', 'min:0', 'max:100'],
            'loan_notify_emails' => ['sometimes', 'nullable', 'string', 'max:2000', $this->validEmails(...)],
            'leave_hod_emails' => ['sometimes', 'nullable', 'string', 'max:1000', $this->validEmails(...)],
            'leave_management_emails' => ['sometimes', 'nullable', 'string', 'max:1000', $this->validEmails(...)],
            'password_min_length' => ['sometimes', 'required', 'integer', 'min:8', 'max:64'],
        ];
    }

    /** Roles that may review attendance: the only sensible alert recipients. */
    protected function reviewerRoles(): array
    {
        return \Spatie\Permission\Models\Role::whereHas('permissions', fn ($q) => $q->where('name', 'review-attendance'))
            ->orderBy('name')->pluck('name')->all();
    }

    /**
     * Every address must belong to an active user who may approve loans (a typo would silently mail nobody).
     * Checked only when the list changes, so an unrelated save is never blocked by someone who has since left
     * (LoanService::approvalRecipients falls back to every approver then).
     */
    protected function approverEmails(string $attribute, mixed $value, \Closure $fail): void
    {
        if (LoanService::emailList($value) == LoanService::emailList(Setting::get($attribute))) {
            return;
        }
        $approvers = app(LoanService::class)->approvers()->map(fn ($u) => strtolower($u->email))->all();
        $unknown = array_diff(LoanService::emailList($value), $approvers);
        if ($unknown) {
            $fail('These addresses are not active users who can approve loans: '.implode(', ', $unknown).'.');
        }
    }

    /** Every comma-separated entry must be a valid email address (blanks and repeats are dropped on save). */
    protected function validEmails(string $attribute, mixed $value, \Closure $fail): void
    {
        $bad = array_filter(LoanService::emailList($value), fn ($e) => ! filter_var($e, FILTER_VALIDATE_EMAIL));
        if ($bad) {
            $fail('These are not valid email addresses: '.implode(', ', $bad).'.');
        }
    }

    public function edit(Request $request)
    {
        $this->allow($request);

        $values = [];
        foreach (array_keys($this->rules()) as $key) {
            $values[$key] = Setting::get($key);
        }
        $values['breaks_enabled'] = (bool) Setting::get('breaks_enabled');
        $values['notifications_enabled'] = (bool) Setting::get('notifications_enabled');
        $values['appeals_enabled'] = (bool) Setting::get('appeals_enabled');
        $values['leave_requests_enabled'] = (bool) Setting::get('leave_requests_enabled');
        $values['perf_timing_enabled'] = (bool) Setting::get('perf_timing_enabled');
        $values['loan_emails_enabled'] = (bool) Setting::get('loan_emails_enabled');
        $values['loan_email_approval_enabled'] = (bool) Setting::get('loan_email_approval_enabled');

        return view('admin.settings', [
            'values' => $values,
            'faceDriver' => config('attendance.face.driver'),
            'faceHealth' => app(FaceVerifier::class)->health(),
            'livenessDriver' => config('attendance.liveness.driver'),
            'reviewerRoles' => $this->reviewerRoles(),
            'isSuperAdmin' => $request->user()->hasRole('Super Admin'),
        ]);
    }

    public function update(Request $request)
    {
        $this->allow($request);

        $data = $request->validate($this->rules() + ['reason' => ['required', 'string', 'max:500']]);
        $data['breaks_enabled'] = $request->boolean('breaks_enabled');
        $data['notifications_enabled'] = $request->boolean('notifications_enabled');
        $data['appeals_enabled'] = $request->boolean('appeals_enabled');
        $data['leave_requests_enabled'] = $request->boolean('leave_requests_enabled');
        $data['perf_timing_enabled'] = $request->boolean('perf_timing_enabled');
        // Only when the form sends it (hidden 0 + checkbox): an older form or API payload must not switch loan emails off.
        foreach (['loan_emails_enabled', 'loan_email_approval_enabled'] as $switch) {
            if ($request->has($switch)) {
                $data[$switch] = $request->boolean($switch);
            }
        }
        foreach (['loan_approval_email_recipients', 'loan_notify_emails', 'leave_hod_emails', 'leave_management_emails'] as $list) {
            if (array_key_exists($list, $data)) {
                $data[$list] = implode(', ', LoanService::emailList($data[$list])) ?: null;
            }
        }
        if (! $request->user()->hasRole('Super Admin')) { // the leave approvers are chosen by a Super Admin only
            unset($data['leave_hod_emails'], $data['leave_management_emails']);
        }
        $reason = $data['reason'];
        unset($data['reason']);

        $old = $new = [];
        foreach ($data as $key => $value) {
            $current = Setting::get($key);
            if ($current != $value) {
                $old[$key] = $current;
                $new[$key] = $value;
                Setting::put($key, $value, $request->user()->id);
            }
        }

        if ($new) {
            ActivityLogger::audit('settings.updated', null, $old, $new, $reason);
        }

        return back()->with('status', 'Settings saved.');
    }

    protected function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-settings'), 403);
    }
}
