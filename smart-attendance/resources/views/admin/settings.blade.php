<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Settings</h2>
    </x-slot>

    @php($field = 'mt-1 block w-full rounded-lg border-gray-300')

    <div class="py-6">
        <div class="max-w-2xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @if (session('status'))
                <div class="bg-green-100 text-green-800 rounded-lg p-3 text-sm">{{ session('status') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-100 text-red-800 rounded-lg p-3 text-sm">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('admin.settings.update') }}" class="bg-white shadow rounded-xl p-6 space-y-5">
                @csrf @method('PUT')

                <div>
                    <div class="font-semibold mb-2">Evening check-out</div>
                    <label class="text-sm font-medium">Check-out verification</label>
                    <select name="checkout_verification_mode" class="{{ $field }}">
                        <option value="full" @selected($values['checkout_verification_mode'] === 'full')>Full: GPS + face + liveness (recommended)</option>
                        <option value="gps_and_face" @selected($values['checkout_verification_mode'] === 'gps_and_face')>GPS + face (liveness only if the morning score was borderline)</option>
                        <option value="gps_only" @selected($values['checkout_verification_mode'] === 'gps_only')>GPS only (allows buddy punching at check-out)</option>
                    </select>
                    <p class="text-xs text-gray-500 mt-1">
                        Every mode checks GPS at check-out. Face and liveness are added in Phases 4-5.
                        "GPS only" means anyone holding the employee's phone at the office can check them out.
                    </p>
                </div>

                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label class="text-sm font-medium">Update check-out window (minutes)</label>
                        <input type="number" name="checkout_update_window_minutes" value="{{ $values['checkout_update_window_minutes'] }}" class="{{ $field }}">
                    </div>
                    <div>
                        <label class="text-sm font-medium">Minimum work minutes before check-out</label>
                        <input type="number" name="min_work_minutes" value="{{ $values['min_work_minutes'] }}" class="{{ $field }}">
                    </div>
                    <div>
                        <label class="text-sm font-medium">Max open hours (then "missing check-out")</label>
                        <input type="number" name="max_open_hours" value="{{ $values['max_open_hours'] }}" class="{{ $field }}">
                    </div>
                    <div>
                        <label class="text-sm font-medium">Page expiry (minutes)</label>
                        <input type="number" name="nonce_ttl_minutes" value="{{ $values['nonce_ttl_minutes'] }}" class="{{ $field }}">
                    </div>
                </div>

                <div>
                    <div class="font-semibold mb-2">Office location (GPS geofence)</div>
                    <p class="text-xs text-gray-500 mb-2">
                        Distance is calculated on the server from the phone's best GPS reading. A scan outside the radius
                        goes to HR review (never "absent"). Use <a href="{{ route('admin.gps-calibration') }}" class="text-indigo-600 underline">GPS calibration</a>
                        to measure real values at the office.
                    </p>
                    <div class="grid sm:grid-cols-2 gap-4">
                        <div>
                            <label class="text-sm font-medium">Latitude</label>
                            <input name="office_latitude" value="{{ $values['office_latitude'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Longitude</label>
                            <input name="office_longitude" value="{{ $values['office_longitude'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Allowed radius (metres)</label>
                            <input name="gps_radius_m" value="{{ $values['gps_radius_m'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Max accepted GPS accuracy (metres)</label>
                            <input name="gps_max_accuracy_m" value="{{ $values['gps_max_accuracy_m'] }}" class="{{ $field }}">
                        </div>
                    </div>
                    <div class="mt-4">
                        <label class="text-sm font-medium">Tries with weak GPS before sending to HR review</label>
                        <input type="number" name="gps_max_attempts" value="{{ $values['gps_max_attempts'] }}" class="{{ $field }}">
                    </div>
                    <p class="text-xs text-gray-500 mt-1">5 m is a target. Phone GPS indoors is often 10-30 m off: test it at the real office before go-live.</p>
                </div>

                <div>
                    <div class="font-semibold mb-2">Face verification</div>
                    <div class="text-sm rounded-lg p-3 mb-3 {{ $faceHealth['ok'] ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-800' }}">
                        Driver <strong>{{ $faceDriver }}</strong>: {{ $faceHealth['message'] }}
                        @if ($faceHealth['model_version']) (model {{ $faceHealth['model_version'] }}) @endif
                        @if ($faceDriver === 'fake') <div>The fake driver does no real recognition. Use "http" in production.</div> @endif
                    </div>
                    <div class="grid sm:grid-cols-3 gap-4">
                        <div>
                            <label class="text-sm font-medium">Match threshold (0-1)</label>
                            <input name="face_match_threshold" value="{{ $values['face_match_threshold'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Minimum quality (0-1)</label>
                            <input name="face_min_quality" value="{{ $values['face_min_quality'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Unclear selfie tries</label>
                            <input type="number" name="face_max_attempts" value="{{ $values['face_max_attempts'] }}" class="{{ $field }}">
                        </div>
                    </div>
                    <p class="text-xs text-gray-500 mt-1">
                        Higher threshold = fewer wrong matches but more genuine employees sent to HR review.
                        A mismatch goes to HR review, never "absent". A face service outage makes scans "pending", never "rejected".
                        @can('view-face-data') <a href="{{ route('admin.face-test') }}" class="text-indigo-600 underline">Test an image</a> @endcan
                    </p>
                </div>

                <div>
                    <div class="font-semibold mb-2">Liveness (anti-spoofing)</div>
                    <p class="text-xs text-gray-500 mb-2">
                        Driver <strong>{{ $livenessDriver }}</strong>. Separate from face matching: it checks that a live person is in
                        front of the camera, not a photo, a screen or a video. A failure goes to HR review, never "absent".
                        @can('view-face-data') Measure real scores in the <a href="{{ route('admin.liveness-lab') }}" class="text-indigo-600 underline">liveness test lab</a> first. @endcan
                    </p>
                    <div class="grid sm:grid-cols-2 gap-4">
                        <div>
                            <label class="text-sm font-medium">Minimum liveness score (0-1)</label>
                            <input name="liveness_min_score" value="{{ $values['liveness_min_score'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Borderline margin</label>
                            <input name="liveness_borderline_margin" value="{{ $values['liveness_borderline_margin'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Active challenge</label>
                            <select name="liveness_challenge" class="{{ $field }}">
                                <option value="none" @selected($values['liveness_challenge'] === 'none')>None (passive only, fastest)</option>
                                <option value="blink" @selected($values['liveness_challenge'] === 'blink')>Blink</option>
                                <option value="turn_head" @selected($values['liveness_challenge'] === 'turn_head')>Turn head slightly</option>
                            </select>
                        </div>
                        <div>
                            <label class="text-sm font-medium">Reject re-used selfies from the last (days)</label>
                            <input type="number" name="liveness_duplicate_days" value="{{ $values['liveness_duplicate_days'] }}" class="{{ $field }}">
                        </div>
                    </div>
                    <p class="text-xs text-gray-500 mt-1">
                        "GPS + face" check-out runs liveness again only when the morning liveness score was below minimum + margin.
                    </p>
                </div>

                <div>
                    <div class="font-semibold mb-2">Data retention (days)</div>
                    <p class="text-xs text-gray-500 mb-2">Applied every night by <code>privacy:purge</code>. Legal holds and records waiting for review are never purged.
                        Agree these periods with legal / HR (docs/retention-table.md).</p>
                    <div class="grid sm:grid-cols-2 gap-4">
                        <div>
                            <label class="text-sm font-medium">Daily selfies</label>
                            <input type="number" name="retention_selfie_days" value="{{ $values['retention_selfie_days'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">GPS readings</label>
                            <input type="number" name="retention_gps_days" value="{{ $values['retention_gps_days'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Verification attempts</label>
                            <input type="number" name="retention_attempt_days" value="{{ $values['retention_attempt_days'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Attendance records</label>
                            <input type="number" name="retention_attendance_days" value="{{ $values['retention_attendance_days'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Audit log</label>
                            <input type="number" name="retention_audit_days" value="{{ $values['retention_audit_days'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Replaced face profiles</label>
                            <input type="number" name="retention_replaced_biometric_days" value="{{ $values['retention_replaced_biometric_days'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Leaver face data (after deactivation)</label>
                            <input type="number" name="leaver_biometric_days" value="{{ $values['leaver_biometric_days'] }}" class="{{ $field }}">
                        </div>
                    </div>
                </div>

                <label class="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="breaks_enabled" value="1" @checked($values['breaks_enabled'])> Record breaks (adds Start break / End break to the attendance page; break time is subtracted from worked hours)
                </label>

                <div class="border-t pt-5">
                    <h3 class="font-semibold">HR notifications</h3>
                    <p class="text-sm text-gray-500">Tell HR when a scan ends pending or rejected. The message has only name, employee ID,
                        date, time, status and a link to the review queue: never photos, scores or locations.
                        Mail must be set up (MAIL_MAILER in .env).</p>
                    <label class="flex items-center gap-2 text-sm mt-3">
                        <input type="checkbox" name="notifications_enabled" value="1" @checked($values['notifications_enabled'])> Send HR notifications
                    </label>
                    <div class="grid sm:grid-cols-3 gap-4 mt-3">
                        <div>
                            <label class="text-sm font-medium">When</label>
                            <select name="notifications_mode" class="{{ $field }}">
                                <option value="instant" @selected($values['notifications_mode'] === 'instant')>Right away</option>
                                <option value="daily_digest" @selected($values['notifications_mode'] === 'daily_digest')>One digest a day ({{ config('attendance.notifications.digest_at') }})</option>
                            </select>
                        </div>
                        <div>
                            <label class="text-sm font-medium">Send to (active members of)</label>
                            <select name="notifications_recipient_role" class="{{ $field }}">
                                @foreach ($reviewerRoles as $role)
                                    <option value="{{ $role }}" @selected($values['notifications_recipient_role'] === $role)>{{ $role }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="text-sm font-medium">Max per employee per day</label>
                            <input type="number" name="notifications_max_per_employee_per_day" value="{{ $values['notifications_max_per_employee_per_day'] }}" class="{{ $field }}">
                        </div>
                    </div>
                </div>

                <div class="border-t pt-5">
                    <h3 class="font-semibold">Appeals</h3>
                    <label class="flex items-center gap-2 text-sm mt-2">
                        <input type="checkbox" name="appeals_enabled" value="1" @checked($values['appeals_enabled'])>
                        Employees may appeal a pending or rejected scan from My attendance (within {{ config('attendance.corrections.max_days_back') }} days;
                        appeals appear in Corrections, the employee is told the decision in the app and by email)
                    </label>
                </div>

                <div class="border-t pt-5">
                    <h3 class="font-semibold">Leave requests</h3>
                    <label class="flex items-center gap-2 text-sm mt-2">
                        <input type="checkbox" name="leave_requests_enabled" value="1" @checked($values['leave_requests_enabled'])>
                        Employees may request their own leave from My leave (HR approves or rejects it on Leave records)
                    </label>
                </div>

                <div class="border-t pt-5">
                    <h3 class="font-semibold">Scan timing (troubleshooting)</h3>
                    <label class="flex items-center gap-2 text-sm mt-2">
                        <input type="checkbox" name="perf_timing_enabled" value="1" @checked($values['perf_timing_enabled'])>
                        Record how long each step of a scan takes (storage/logs/perf.log and the Server-Timing header).
                        Durations only: no photos, scores, locations or names. Switch off when done measuring.
                    </label>
                </div>

                <div class="border-t pt-5">
                    <h3 class="font-semibold">Payroll</h3>
                    <div class="grid sm:grid-cols-3 gap-4 mt-2">
                        <div>
                            <label class="text-sm font-medium">Pay period starts on day (1-28)</label>
                            <input type="number" name="payroll_period_start_day" min="1" max="28" value="{{ $values['payroll_period_start_day'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Overtime after (minutes per day)</label>
                            <input type="number" name="payroll_overtime_threshold_minutes" min="0" max="1440" value="{{ $values['payroll_overtime_threshold_minutes'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Overtime multiplier (exported only)</label>
                            <input type="number" step="0.05" name="payroll_overtime_multiplier" min="1" max="5" value="{{ $values['payroll_overtime_multiplier'] }}" class="{{ $field }}">
                        </div>
                    </div>
                    <p class="text-xs text-gray-500 mt-1">Change the start day only between pay periods; periods that are already locked keep their dates.</p>
                </div>

                <div class="border-t pt-5">
                    <h3 class="font-semibold">Asset loans</h3>
                    <input type="hidden" name="loan_emails_enabled" value="0">
                    <label class="flex items-center gap-2 text-sm mt-2">
                        <input type="checkbox" name="loan_emails_enabled" value="1" @checked($values['loan_emails_enabled'])>
                        Send loan emails (when off, no loan email is sent; in-app notices and the borrow flow still work)
                    </label>
                    <div class="mt-3">
                        <label class="text-sm font-medium" for="loan_approval_email_recipients">New-request email goes to (comma separated)</label>
                        <input id="loan_approval_email_recipients" name="loan_approval_email_recipients" value="{{ old('loan_approval_email_recipients', $values['loan_approval_email_recipients']) }}" class="{{ $field }}">
                        <p class="text-xs text-gray-500 mt-1">Each must be an active user who can approve loans. Leave empty to email every approver. Everyone with the approve permission can still approve.</p>
                    </div>
                    <div class="mt-3">
                        <label class="text-sm font-medium" for="loan_notify_emails">Also email these addresses (comma separated, no account needed)</label>
                        <textarea id="loan_notify_emails" name="loan_notify_emails" rows="2" class="{{ $field }}">{{ old('loan_notify_emails', $values['loan_notify_emails']) }}</textarea>
                        <input type="hidden" name="loan_email_approval_enabled" value="0">
                        <label class="flex items-center gap-2 text-sm mt-2">
                            <input type="checkbox" name="loan_email_approval_enabled" value="1" @checked($values['loan_email_approval_enabled'])>
                            Approve / Reject buttons in the email work without login (personal link, expires, works once; switch off if a link is forwarded)
                        </label>
                        <p class="text-xs text-gray-500 mt-1">They get the new-request email with the full stock table. Each address gets one email, even if listed twice or also an approver. To approve they still need to log in with approve permission.</p>
                    </div>
                    <div class="grid sm:grid-cols-2 gap-4 mt-3">
                        <div>
                            <label class="text-sm font-medium">Review link in the email works for (days)</label>
                            <input type="number" name="loan_review_link_days" min="1" max="30" value="{{ $values['loan_review_link_days'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">"Due soon" reminder, days before return</label>
                            <input type="number" name="loan_due_soon_days" min="1" max="14" value="{{ $values['loan_due_soon_days'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Overdue reminder every (days)</label>
                            <input type="number" name="loan_overdue_reminder_interval_days" min="1" max="30" value="{{ $values['loan_overdue_reminder_interval_days'] }}" class="{{ $field }}">
                        </div>
                        <div>
                            <label class="text-sm font-medium">Max overdue reminders per loan (0 = no limit)</label>
                            <input type="number" name="loan_overdue_reminder_max" min="0" max="100" value="{{ $values['loan_overdue_reminder_max'] }}" class="{{ $field }}">
                        </div>
                    </div>
                </div>

                <div class="border-t pt-5">
                    <h3 class="font-semibold">Passwords</h3>
                    <label class="text-sm font-medium" for="password_min_length">Minimum password length (every role, at least 8)</label>
                    <input id="password_min_length" type="number" name="password_min_length" min="8" max="64" value="{{ old('password_min_length', $values['password_min_length']) }}" class="{{ $field }}">
                    <p class="text-xs text-gray-500 mt-1">Any characters are allowed. No upper / lower case, number or symbol rule, and passwords never expire. Applies to the next password change.</p>
                </div>

                <div>
                    <label class="text-sm font-medium">Reason for change (saved in the audit log)</label>
                    <input name="reason" class="{{ $field }}" required>
                </div>

                <div class="flex justify-end">
                    <button class="px-5 py-2 bg-indigo-600 text-white rounded-lg">Save settings</button>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
