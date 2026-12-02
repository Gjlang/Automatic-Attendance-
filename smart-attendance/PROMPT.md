# Prompt: Build the Smart Attendance System (Laravel)

You are a senior Laravel engineer. Build a web-based employee attendance system in this Laravel project, phase by phase. Complete one phase at a time, run its tests, summarise what you did, and wait for my "continue" before starting the next phase. Do not invent a product name: use `config('app.name')` everywhere so I can rename it later.

## 1. Goal

Employees check in and check out from their own smartphone browser by scanning one permanent office QR code. The system verifies who they are and where they are, then records attendance using server time. HR and management monitor every employee from an Admin Dashboard, and admins can export all logs.

Objectives:
- Stop buddy punching (face match + liveness).
- Stop check-ins from home or on the way to the office (GPS geofence).
- Detect late arrival and early departure automatically.
- Give HR a central dashboard, per-employee profile, correction workflow and reports.
- Keep a complete, exportable audit trail.

## 2. Stack

- Laravel (latest stable), PHP 8.3+, MySQL, Blade + Tailwind CSS, Alpine.js for small interactions.
- Auth: Laravel Breeze (Blade). Roles and permissions: `spatie/laravel-permission`.
- Exports: `maatwebsite/excel` (xlsx and csv) and `barryvdh/laravel-dompdf` (pdf).
- QR: `simplesoftwareio/simple-qrcode` (generate once, print, permanent).
- Queues: database queue driver for exports and face processing.
- Frontend APIs: Browser Geolocation API (with `enableHighAccuracy: true`) and MediaDevices `getUserMedia` for the selfie. Make it a PWA (manifest + service worker, installable).
- Tests: Pest or PHPUnit, feature tests for every rule in section 6.

## 3. Roles and permissions

| Role | Can do |
|---|---|
| Super Admin | Everything, system settings, office config, user and role management, all log exports, access to raw face photos and templates |
| HR Admin | Monitor all employees, review pending and rejected attendance, approve and make corrections, manage leave and authorized absence, generate reports, export attendance logs. No access to raw face templates. Access to attendance photos only with the `view-attendance-photos` permission, and every view is logged |
| Management | Read-only summaries and authorized reports |
| Employee | Own attendance history, own verification status, submit correction requests |

Use permissions (not role names) in policies and gates, for example: `view-all-attendance`, `correct-attendance`, `review-attendance`, `view-attendance-photos`, `view-face-data`, `export-logs`, `manage-settings`, `manage-employees`.

## 4. Attendance flow

### 4.1 One-time face registration
1. Employee logs in.
2. Opens camera, captures a selfie (guide with an on-screen oval, require good lighting, single face).
3. Backend sends the image to the face service, gets an embedding.
4. Store the embedding **encrypted** (Laravel `encrypted` cast or `Crypt`), linked to the employee. Store the registration photo on a private disk, not publicly reachable.
5. Mark `face_registered_at`. Employees cannot check in until this is done.
6. Registration requires a recorded privacy consent/notice acknowledgement (see section 9). HR can reset a registration with a mandatory reason, and that is logged.

### 4.2 Daily check-in and check-out
1. Employee scans the permanent QR, which opens `/attendance` (route name `attendance.show`). The login session stays active so they do not log in every time (use a long-lived remember session, redirect back to `/attendance` after login).
2. System identifies the logged-in employee and decides whether this is a check-in or check-out (first valid record of the day = check-in, next = check-out; allow explicit override only if shifts require it).
3. Browser requests location permission and returns latitude, longitude, accuracy. Take several readings (for example up to 5 over 5 seconds) and send the best one (lowest accuracy value), plus the full set for the log.
4. Employee takes a fresh selfie.
5. Backend runs: GPS validation, face match, liveness check, time validation.
6. Backend saves an attendance record and a verification log row, and returns a result screen.

The same flow applies to check-out. Require a one-time server-issued nonce per attempt (stored in session, expires in 2 minutes) so a captured request cannot be replayed.

### 4.3 Same-day morning and evening scan (one QR, no starting over)

The employee scans the same permanent QR in the morning (check-in) and in the evening (check-out). The evening scan must be effortless and must continue from the morning, not start from scratch.

- **One tap flow:** scanning the QR opens `/attendance`. If the employee already has an open check-in today, the page automatically becomes "Check-out" mode (title, button text and colour change, show "Checked in at 08:45"). No menu, no choosing, no re-login.
- **Session stays:** keep the login session alive for the whole workday and across days (remember me, 30 days, refreshed on use). The employee should never type a password for a normal scan. Only ask to log in again if the session expired or the device changed.
- **Trusted device:** on the first successful check-in, bind the browser/device (device token cookie plus stored fingerprint hash). On the evening scan, the same device skips every setup step. A new or unknown device requires full login plus an HR-visible flag "new device".
- **Reuse the day's context:** the day record created at check-in (`attendance_days`) holds the employee, schedule, expected end time, office, device and check-in verification result. The check-out reads this and does not ask for anything already known. No re-registration, no repeated consent or instructions screens.
- **Fast verification at check-out:** run the same checks in the background automatically, with the fewest taps possible:
  1. GPS is captured automatically as soon as the page opens (multi-reading, best accuracy), with no extra button.
  2. The front camera opens straight away and auto-captures when a single clear face is detected (no shutter button).
  3. Face match and liveness run, then the result screen appears.
  The total target is under 10 seconds and 1 tap (or 0 taps).
- **Configurable strictness** (`settings.checkout_verification_mode`, editable by Super Admin):
  - `full` (default): GPS + face + liveness, exactly like check-in, but with the one-tap UX above.
  - `gps_and_face`: GPS + face match, liveness only if the morning liveness score was borderline.
  - `gps_only`: GPS + trusted device only (lowest security, show a warning in the settings page that this allows buddy punching at check-out).
- **Rules for the same day:**
  - Only one check-in and one check-out per employee per day by default. A second scan after check-out shows "You already checked out at 17:32" with a button "Update check-out time" (allowed only until `settings.checkout_update_window_minutes`, default 30, otherwise it goes to a correction request).
  - A check-out scan with no check-in today shows "No check-in found today" and offers to start a correction request instead of silently creating a check-in.
  - Night shifts or work that passes midnight: link the check-out to the open day record, not to the calendar date (`attendance_days.opened_at` / `closed_at`).
  - If the employee scans again very soon after check-in (for example within `settings.min_work_minutes`, default 10), ask for confirmation before treating it as a check-out.
- **Same security as always:** nonce per attempt, server time, and full logging of every scan (attempt, GPS, face, liveness) in the logs from section 9. The check-in and check-out of one day must be linked together (`attendance_days.id`) so HR sees them as one workday with total hours.
- **Tests:** morning scan then evening scan on the same device (auto check-out mode, no login), unknown device on evening scan, double check-out, check-out without check-in, scan within minimum work minutes, past-midnight shift.

## 5. GPS geofencing

- Office coordinates, allowed radius and accuracy threshold are stored in a `settings` table and editable by Super Admin (not hard-coded). Defaults: radius 5 metres, max accepted accuracy 10 metres (placeholder, to be tuned after on-site testing).
- Calculate distance on the server with the Haversine formula. Never trust a distance computed by the browser.
- Decision logic:

| Condition | Result |
|---|---|
| Distance <= radius and accuracy <= threshold | `location_verified` |
| Distance > radius and accuracy <= threshold | `rejected_outside_radius` (goes to HR review) |
| Accuracy > threshold | `pending_low_accuracy` (ask the employee to retry up to 3 times first, then pending for HR review) |
| Permission denied | Attendance cannot proceed, show instructions to enable location |
| Location unavailable or timeout | `pending_location_unavailable` |

- Consider the accuracy circle: a record is `location_verified` only if it passes the rule above; also store `distance_m` and `accuracy_m` so HR can see borderline cases.
- Flag suspicious signals (impossible accuracy of 0, identical coordinates repeated across many attempts, large jump between attempts, user-agent hints of mock location). Store flags in `gps_flags` (JSON). Note in code comments that browser GPS cannot fully prevent spoofing.
- Build an admin-only "GPS calibration" page: stand at the office, record N readings, show min/avg/max error, and suggest a threshold. The goal is to test the 5-metre rule on site before go-live.
- Make the location provider pluggable (`LocationVerifier` interface) so an NFC or Bluetooth beacon check can be added later without rewriting the attendance flow.

## 6. Face recognition and liveness

PHP has no good native face models, so define two interfaces and make the driver configurable in `config/attendance.php`:

```php
interface FaceVerifier   { public function embed(string $imagePath): FaceEmbeddingResult;
                           public function compare(array $storedEmbedding, string $imagePath): FaceMatchResult; }
interface LivenessVerifier { public function check(string $imagePath, array $context = []): LivenessResult; }
```

Drivers:
1. `fake` driver for local development and tests (deterministic).
2. `http` driver that calls a small separate Python service (FastAPI, for example with InsightFace or DeepFace) over an internal network, with a shared secret. Include a minimal reference implementation of that service in `/face-service` with a Dockerfile and `/embed`, `/compare`, `/liveness` endpoints.
3. Leave a documented stub for a managed provider (for example AWS Rekognition Face Liveness) behind the same interfaces.

Rules:
- Face matching and liveness are separate checks with separate results, thresholds and logs. A normal face model alone cannot detect a photo or replayed video.
- Thresholds (match score, liveness score) live in `settings`, editable by Super Admin.
- Results:

| Result | Action |
|---|---|
| Match + liveness passed | `verified` |
| No match | `rejected_face_mismatch` (HR review) |
| Liveness failed | `rejected_liveness` (HR review) |
| No face detected / multiple faces / blurry | Ask for another selfie (max 3 tries per attempt) |
| Camera unavailable | `pending_camera_unavailable` |

- Store each attendance selfie on a private disk with a randomised path. Show it to HR only via a signed, short-lived, permission-checked route, and write an access log each time.
- Never log or display raw embeddings. Only Super Admin with `view-face-data` can trigger a re-registration, never see the vector itself.

## 7. Attendance validation rules

| Condition | Result |
|---|---|
| GPS valid + face match + liveness + before or at start time + grace | `present_on_time` |
| Same, after grace period | `present_late` |
| GPS outside radius | `rejected` -> HR review |
| GPS accuracy insufficient | `pending_verification` |
| Face mismatch | `rejected` -> HR review |
| Liveness failed | `rejected` -> HR review |
| GPS or camera unavailable | `pending_verification` |
| No check-in by end of day | `absent`, but only after considering approved leave, public holidays and shift |
| Check-out before scheduled end | `early_departure` |
| No check-out | `missing_checkout` -> HR review |

Important: a failed verification never automatically makes someone absent. It goes to the HR review queue. Always use **server time** (`now()` in the configured timezone, default `Asia/Kuala_Lumpur`). Never trust a device timestamp, but store the device timestamp for comparison.

Support: working-hour schedules per employee or department (start, end, grace minutes), public holidays, approved leave, and optional break recording (make breaks a setting, off by default).

A scheduled command (`attendance:close-day`, runs nightly) marks absences, missing check-outs and unresolved pending records.

## 8. Admin Dashboard

### 8.1 Overview (today)
Cards: Total employees, Present, Late, Absent, Not checked in, Checked out, Pending verification, Attendance percentage. Auto-refresh every 60 seconds.

### 8.2 Employee attendance table
Columns: employee, check-in, check-out, location result, face result, liveness result, status. Search, filter and sort by name, employee ID, department, date range, status and verification result. Server-side pagination.

### 8.3 Individual employee profile
Employee info, attendance history (daily, weekly, monthly), punctuality (late count and trend), GPS records (coordinates, distance, accuracy), face verification history (result, score), attendance photos (permission-gated), working hours total, absence and leave history, monthly summary.

### 8.4 Review and corrections
- Review queue for rejected and pending attendance, with the reason for failure and the evidence (distance, accuracy, scores, photo if permitted).
- Approve or reject employee correction requests.
- HR can correct a record with a **mandatory reason**; keep the original values, never overwrite silently.
- Record authorized absences and leave.
- Show change history with who, when and why.

### 8.5 Reports
Daily, weekly, monthly attendance; late arrivals; absences; working hours; verification failures. Each exportable to Excel and PDF.

## 9. Logs and export (required)

Admins must be able to export **all logs** from the admin area. Build a "Logs" section with these log types, each with its own searchable, filterable, paginated table and export:

| Log | Contents |
|---|---|
| Attendance log | Every attendance record: employee, type (in/out), server time, device time, final status, linked verification attempt, who last modified |
| Verification attempt log | Every attempt, including failures and retries: GPS result, face result and score, liveness result and score, failure reason, IP, user agent, nonce id |
| GPS log | Every reading: latitude, longitude, accuracy, distance from office, flags |
| Audit log | Every manual change to attendance, settings, roles, thresholds, employee data: who, what (old and new values), when, why, IP |
| Access log | Who viewed attendance photos, employee profiles, face data actions, and exports |
| Login and security log | Logins, failed logins, logouts, role changes, password resets |
| Export log | Every export: who, which log, filters used, format, row count, time |
| Correction request log | Requests, decision, decided by, reason |

Export requirements:
- Formats: CSV, Excel (xlsx) and PDF (PDF only for reports up to a sensible row limit, otherwise offer xlsx or csv).
- An "Export all logs" action that produces one xlsx workbook with one sheet per log type, plus a per-log export button on each table. Respect the filters currently applied (date range, employee, department, status, log type).
- Large exports run on a queued job, show progress/"preparing" status, then provide a download link that is permission-checked and expires after 24 hours. Use chunked queries (`chunk()` / `lazy()`) so memory stays flat.
- Only users with `export-logs` can export. HR Admin can export attendance, verification, GPS and correction logs; only Super Admin can export audit, access, security and export logs. Management cannot export raw logs.
- Every export is itself written to the export log. Exports must not include raw face embeddings, and must not include attendance photos (include a photo reference ID only).
- Make the logs append-only: no update or delete routes, no model events that allow editing, and a DB-level safeguard where practical (for example a restricted DB user or triggers). Soft-delete is not allowed on log tables.
- Use a generic `ActivityLogger` service so every module writes to the audit log consistently.

## 10. Database (suggested, adjust sensibly)

- `users` (employee_id, name, email, password, department_id, position, status, face_registered_at, consent_accepted_at, consent_version)
- `departments`
- `work_schedules` (name, start_time, end_time, grace_minutes, working_days) and `employee_schedules`
- `holidays`, `leaves`
- `face_profiles` (user_id, embedding_encrypted, model_version, registration_photo_path, created_at, deleted_at, deleted_reason)
- `attendance_days` (user_id, work_date, opened_at, closed_at, check_in_record_id, check_out_record_id, trusted_device_id, expected_end_at, total_minutes, status)
- `trusted_devices` (user_id, device_token_hash, fingerprint_hash, label, first_seen_at, last_seen_at, revoked_at)
- `attendance_attempts` (user_id, nonce, type, started_at, finished_at, ip, user_agent, device_time, server_time, final_result)
- `gps_readings` (attempt_id, latitude, longitude, accuracy_m, distance_m, flags json, created_at)
- `face_verifications` (attempt_id, selfie_path, match_score, match_result, liveness_score, liveness_result, failure_reason, model_version)
- `attendance_records` (user_id, date, type, server_time, status, attempt_id, source [auto|manual_correction], reviewed_by, reviewed_at)
- `correction_requests` (user_id, attendance_record_id, requested_change json, reason, status, decided_by, decided_at, decision_reason)
- `audit_logs` (actor_id, action, subject_type, subject_id, old_values json, new_values json, reason, ip, user_agent, created_at)
- `access_logs` (actor_id, resource_type, resource_id, action, ip, created_at)
- `export_logs` and `exports` (requested_by, log_types json, filters json, format, status, file_path, row_count, expires_at)
- `settings` (key, value, updated_by)

Add indexes for date, user_id, status, and any column used in filters. Use foreign keys, enums or backed PHP enums for statuses, and Eloquent factories and seeders (demo employees, one of each role, sample attendance in every status).

## 11. Security and privacy (Malaysia PDPA)

- HTTPS only, secure and httpOnly session cookies, CSRF on all forms, rate-limit the attendance endpoints and login, lockout on repeated failures, strong password rules, optional 2FA for admin roles.
- Encrypt biometric data at rest (embeddings encrypted, photos on a private disk) and in transit. No public URLs to selfies or registration photos.
- Role and permission checks on every route and every export, enforced with policies, with tests.
- Privacy notice and consent screen before face registration, versioned and recorded. Note in docs that consent alone may not be a sufficient legal basis in an employment setting and the company should review it under the PDPA 2010 and the 2024 amendments, including whether a DPO and a DPIA are needed.
- Configurable retention periods per data type (registration photos, embeddings, daily selfies, GPS records, attendance logs, audit logs) with a scheduled command `privacy:purge` that deletes expired data and logs what it purged. Provide a way to delete an employee's biometric data when they leave.
- Backups must be encrypted. Document this in the README.
- Never put biometric data, tokens or coordinates in application error logs.

## 12. UX requirements

- Mobile first, large buttons, clear step-by-step screen: Location -> Selfie -> Result. Show clear messages for every failure and what to do next (for example "Move closer to the entrance and try again").
- Result screen shows check-in time, status (on time, late, pending, rejected) and what happens next.
- Admin area is responsive and fast on desktop. Use Blade components, consistent Tailwind styling, accessible forms.

## 13. Phases (stop after each one)

1. **Foundation**: auth, roles and permissions, employee management, departments, schedules, settings table, base migrations, seeders, audit logging service.
2. **QR and basic attendance**: permanent QR generation page (printable), `/attendance` page, check-in and check-out with server time, session handling, nonce, and the same-day morning/evening one-scan flow from section 4.3 (auto check-out mode, trusted device, `attendance_days`).
3. **GPS geofencing**: Haversine, settings-driven radius and accuracy, multi-reading capture, flags, GPS calibration page, `LocationVerifier` interface.
4. **Face registration and matching**: consent screen, registration flow, `FaceVerifier` interface, fake and http drivers, `/face-service` reference implementation.
5. **Liveness and anti-spoofing**: `LivenessVerifier`, thresholds, separate logging and tests.
6. **Admin dashboard**: overview cards, employee table with filters, individual profile, review queue.
7. **Corrections, reports and log exports**: correction workflow, reports (xlsx and pdf), full log section and queued exports as defined in section 9, nightly close-day command.
8. **Privacy and hardening**: retention purge command, access logging for photos, 2FA for admins, rate limits, security review checklist, README for deployment and backups.
9. **Pilot checklist**: on-site GPS test script, pilot with a small group, tuning guide for thresholds. (Payroll, multi-branch and NFC or Bluetooth are future work. Only leave extension points.)

## 14. Definition of done for every phase

- Migrations, models, policies, controllers, form requests, Blade views and routes complete.
- Feature tests for the rules in this document (especially sections 5, 6, 7, 9 and permissions). Tests must pass.
- No hard-coded secrets, office coordinates or thresholds.
- Short summary at the end: what was built, files changed, how to test it manually, open questions.

## 15. Before you start

Read the existing project (Laravel version, auth scaffolding, existing users table, folder conventions) and adapt to it instead of duplicating. If something important is ambiguous, ask me a short list of questions first, in this order of importance: working hours and grace period, whether breaks are recorded, which face recognition driver to use, photo and biometric retention periods, and whether HR can see attendance photos by default.
