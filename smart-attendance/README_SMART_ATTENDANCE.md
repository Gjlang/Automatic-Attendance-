# Smart Attendance System: starter (Phase 1 + 2)

Laravel code for the Smart Attendance System. Built from `PROMPT.md` (the full spec).

## What is inside

Phase 1, foundation
- Login (Laravel Breeze), public registration closed, accounts created by admins only
- Roles and permissions: Super Admin, HR Admin, Management, Employee
- Employee management (search, create, edit, deactivate), departments, work schedules
- Settings table (editable by Super Admin) and an append-only audit log (`ActivityLogger`)
- Artisan command to create a production admin: `php artisan attendance:make-admin email name`

Phase 2, QR and same-day morning/evening scan
- Printable permanent office QR (Admin > Office QR code)
- One page `/attendance` for both scans: morning = check-in, evening = check-out, automatically
- Login session lasts 30 days, so employees never retype a password for a normal scan
- Trusted device (cookie): the same phone in the evening needs no setup; a new phone is flagged for HR
- One workday record links check-in and check-out and calculates worked minutes
- Late / on time / early departure from the work schedule, using server time
- Rules: confirm if scanning within 10 minutes of check-in, update check-out within 30 minutes,
  open days older than 20 hours become "missing check-out", work past midnight works
- Replay protection (one-time nonce per page), rate limiting
- 20 feature tests in `tests/Feature/AttendanceFlowTest.php`

## Not built yet (next phases, see PROMPT.md section 13)

3 GPS geofence, 4 face registration/matching, 5 liveness, 6 admin dashboard, 7 corrections + reports + log export,
8 privacy and hardening, 9 pilot. Until phases 3-5 exist, check-in/out only records time and device,
so do NOT use this for real attendance yet.

## Install (on your own computer)

Needs PHP 8.3+, Composer, Node 20+.

    ./setup.sh smart-attendance
    cd smart-attendance
    php artisan test
    php artisan serve

Seeded accounts: annie@bluedale.com.my and lyndon@bluedale.com.my (Super Admin), chang@bluedale.com.my (HR Admin).
The first password is `INITIAL_ADMIN_PASSWORD` from .env, or a random one printed by the seeder; it must be changed
at first login. Employees are added one by one in Admin > Employees, together with their face photo.

## Phase 1 additions

- Holidays (Admin > Holidays), leave records with approve / reject / cancel (reason required, audited),
  per-employee schedule history (employee edit page), CSV import with preview (Admin > Employees > Import CSV).
- Employee edit page: last attendance, trusted devices with "Revoke" (reason required, audited).
- Employees are deactivated, never deleted. A deactivated account is signed out and cannot log in.
- Read-only audit log viewer (Admin > Audit log) for users with `export-logs`.
- Security: login throttle (5/min per email+IP) plus account lockout (10 failures from any IP = 15 minutes),
  admin roles need 12+ character passwords, secure cookies and HTTPS redirect when `APP_ENV=production`,
  security headers on every page (CSP is report-only for now).

## Phase 2 additions

- `php artisan attendance:close-day [--date=Y-m-d]` marks absent / holiday / on_leave / pending_review for employees with
  no check-in, and open days past `max_open_hours` as missing_checkout. Default run covers yesterday and today.
  Safe to run repeatedly. Scheduled at 23:59 and 04:00, so the scheduler must run:
  `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`
- Day meaning is stored in `attendance_days.day_status` (present, late, absent, on_leave, holiday, missing_checkout,
  pending_review). `status` keeps the record lifecycle (open, closed, missing_checkout, no_scan).
- Shifts: a scan belongs to the nearest shift window, so 00:30 on a 22:00-06:00 shift is late for the previous date.
- A scan after the middle of the shift with no check-in shows "No check-in found today" instead of a silent late check-in.
- Breaks (Settings > Record breaks, off by default): Start/End break on the attendance page, subtracted from worked time.
- My attendance (`/my-attendance`): month calendar, in/out list, totals. Own data only.
- PWA: `/manifest.webmanifest`, `public/sw.js` (caches build assets and icons only, never pages or attendance),
  install hint on the attendance page. Icons in `public/icons` are placeholders.
- Rate limit on attendance POSTs: per user (10/min) and per IP (120/min), set by `ATTENDANCE_RATE_PER_USER` / `ATTENDANCE_RATE_PER_IP`.
- A4 printable QR with English and Malay instructions: Admin > Office QR code > Open A4 print version.

## Phase 3: GPS geofence

- Every check-in, and check-out in every `checkout_verification_mode`, needs location. The attendance page takes up to
  5 readings in about 5 seconds and sends all of them. The server uses the most accurate one and computes the distance
  (Haversine) itself. A distance sent by the browser is ignored.
- Results stored on the attempt (`location_result`, `distance_m`, `accuracy_m`, `location_borderline`, `gps_flags`)
  and every reading in `gps_readings` (append-only):

  | Situation | Result | What happens |
  |---|---|---|
  | Inside radius, accuracy OK | `location_verified` | present_on_time / present_late |
  | Outside radius, accuracy OK | `rejected_outside_radius` | record `rejected`, HR review, employee can scan again |
  | Accuracy worse than threshold | retry, then `pending_low_accuracy` on try 3 (`gps_max_attempts`) | record `pending_verification`, HR review |
  | Location blocked | no record | instructions for iPhone and Android |
  | Unavailable / timeout | `pending_location_unavailable` | record `pending_verification`, HR review |
  | Office point not set | `pending_office_not_configured` | record `pending_verification`, HR review |

- Spoofing flags (stored, sent to HR review, never a rejection on their own): accuracy exactly 0, no variation between
  readings, same exact coordinates in 3+ earlier attempts or by 3+ other users, impossible speed between attempts,
  mock-location hints. **Browser GPS cannot fully prevent spoofing**; face match and liveness (Phases 4-5) are the real defence.
- `LocationVerifier` interface (`app/Services/Location`) is the place to add an NFC tag or Bluetooth beacon driver later
  (`ATTENDANCE_LOCATION_DRIVER`).
- Admin > GPS calibration (Super Admin): record readings on a phone, see min/avg/max, apply recommended thresholds,
  or save the average position as the office point. Both actions need a reason and are audited.

## Phase 4: face registration and matching

- First visit to `/attendance`: privacy notice (`resources/views/privacy/face-notice.blade.php`, editable; bump
  `FACE_CONSENT_VERSION` after changes), then one-time registration (3 frames, best one kept, exactly one face required).
- Every check-in, and check-out unless `checkout_verification_mode = gps_only`: the front camera auto-captures a selfie
  (no shutter button) and the server compares it with the registered face. Order: GPS, then face.

  | Face result | What happens |
  |---|---|
  | Match | verified (if GPS is verified too) |
  | Mismatch | `rejected_face_mismatch`, HR review, never absent |
  | No face / several faces / blurry | "try again", on try 3 (`face_max_attempts`) `pending_face_unclear` |
  | Camera blocked or missing | `pending_camera_unavailable` |
  | Face service down or slow | `pending_face_service_unavailable`, queued re-check (`RetryFaceVerification`), page shows "Verifying..." and polls |

- Embeddings: `encrypted:array` cast, hidden from arrays/JSON, never in logs, audit entries or the test tool.
  Photos: private disk (`storage/app/private/face/...`), random file names, no public URL.
- Selfies are only viewable through a signed link that expires after 5 minutes, needs `view-attendance-photos`, and
  writes an access log row on every view (links on the employee edit page).
- HR (`manage-employees`) can reset a registration with a reason; the old profile is kept as "replaced".
- Drivers (`FACE_DRIVER`): `fake` (tests/dev: image size decides the result, everyone matches in a browser),
  `http` (Python service in `face-service/`, see its README), `managed` (documented stub for e.g. AWS Rekognition).
- The queue must run for re-checks after an outage: `php artisan queue:work` (supervisor in production).

## Phase 5: liveness and anti-spoofing

Face matching alone accepts a photo of the right person. Liveness is a separate check with its own results,
threshold (`liveness_min_score`) and log table (`liveness_checks`).

**Capture strategy (chosen): passive liveness on a burst, optional active challenge.**
- The attendance page takes the selfie plus 3 more frames over about 1.5 seconds, with no extra tap. Passive
  liveness keeps the scan under 10 seconds, which matters twice a day for every employee.
- Optional active challenge (`liveness_challenge`: none | blink | turn_head). The server picks it when the page is
  opened and stores it inside the one-time nonce (2 minutes). The submitted burst is judged against the server's copy;
  a challenge sent by the client is ignored, and a burst recorded for one attempt cannot be replayed on another.
  Turn it on if the lab shows the passive score alone does not separate photos from faces well enough.

**Order:** GPS, then face match, then liveness. All must pass for a verified scan.

| Liveness result | What happens |
|---|---|
| `liveness_passed` | verified (if GPS and face are verified) |
| `rejected_liveness` | HR review, never absent. Reasons: low score, `challenge_failed`, `duplicate_image`, `identical_frames`, `exif_present`, `inconsistent_frames` |
| `pending_liveness_service_unavailable` | pending + queued re-check, never rejected |

**Anti-replay (server side, no service needed, `ReplayGuard`):**
- every upload carries the attempt's one-time nonce;
- re-used selfie: perceptual hash (64-bit dHash) within 5 bits of one of the employee's selfies from the last
  `liveness_duplicate_days` days;
- byte-identical frames in one burst (a still image fed instead of a camera);
- EXIF metadata present: the page captures from a canvas, which never writes EXIF, so EXIF means a photo file was
  injected; frames of different sizes are rejected too.

**Check-out:** `full` runs liveness again; `gps_and_face` only when the morning liveness score was below
minimum + `liveness_borderline_margin`; `gps_only` never.

**Per-check summary** on every attempt: `location_result`, `face_result` / `face_score`,
`liveness_result` / `liveness_score`, `final_result` (for the Phase 6 dashboard).

**Liveness test lab** (Admin > Liveness test lab, `view-face-data`): capture a burst of a live face, a printed photo,
a phone screen and a video; every result is logged in `liveness_lab_tests` (no images kept) and summarised per type.

### Measured thresholds (fill in from the lab before go-live)

| Sample | Tests | Min | Avg | Max |
|---|---|---|---|---|
| live face | | | | |
| printed photo | | | | |
| phone screen photo | | | | |
| video on screen | | | | |

Chosen `liveness_min_score`: ____ (between the highest spoof score and the lowest live score).

### Known weaknesses

- The reference `/liveness` in `face-service/` uses heuristics (micro-motion between frames, screen moire in the
  spectrum) unless an anti-spoofing ONNX model is supplied with `LIVENESS_MODEL_PATH` (e.g. MiniFASNet).
  The heuristics alone are weak: a good-quality video replay or a 3D mask can pass. Use a real model or a managed
  provider (see `ManagedLivenessVerifier`) for production.
- A rooted phone or a virtual camera can inject a pre-recorded live video; the nonce-bound challenge makes this
  harder, not impossible.
- Lighting and cheap front cameras lower scores for genuine employees: tune with the lab on the phones people use.
- The duplicate check only compares the same employee's selfies (not across employees).

## Phase 6: admin dashboard

- **Admin > Attendance dashboard** (`view-all-attendance`): today's cards (total, present, late, absent, not checked
  in, checked out, pending verification, on leave, holiday, attendance %) refreshed every 60 s from
  `/admin/attendance/overview` (cached 30 s). Leave, holidays and days off are excluded from the percentage.
  Clicking a card filters the table.
- Table: one row per employee per day, with search, department, date range (max 31 days), status, verification result and
  needs-review filters, sortable columns, and pagination that keeps the filters. Location / face / liveness columns
  show check-in / check-out results.
- Charts (inline SVG, each with a "Show as table" fallback): attendance rate per day (30 days), late arrivals by department.
- **Employee profile** `/admin/employees/{id}/attendance`: info, schedule, devices, month summary, 12-week late
  trend, daily / weekly / monthly history, leave and absences, and (with `view-verification-details`) GPS records, face and
  liveness scores, and photo links (only with `view-attendance-photos`; every view logged). Every profile view writes an
  access log row.
- **Review queue** (`review-attendance`): rejected, pending and flagged scans, oldest first, with evidence and how long
  each has been waiting. Approve, reject or request a retake, always with a comment. Approve turns the record into
  its valid status (judged at the original scan time) and fixes the day record; `original_status` and the audit log
  keep the old values. Rejecting a check-in marks the day absent. A retake shows a notice on the employee's
  attendance page.
- **Management** has `view-all-attendance` + `view-reports` only: cards, statuses and hours, never coordinates, scores,
  photos or the review queue. The new permission `view-verification-details` (Super Admin, HR) gates raw evidence.
- Performance: indexes for the filters and the review queue; the table is built with a fixed number of queries
  (a test checks the count does not grow with employees).
- Local demo data: `DemoAttendanceSeeder` (runs with `migrate:fresh --seed` in local) puts employees in every status today.

## Phase 7: corrections, reports and log export

**Corrections** (`correct-attendance`, Admin > Corrections)
- Employees: My dashboard > Correction requests: date, check-in and/or check-out time, reason, optional PDF/JPG/PNG
  (private disk, 4 MB). One pending request per date, up to 31 days back.
- HR approves or rejects with a mandatory reason. Approval adds new `attendance_records` rows
  (`source = manual_correction`, linked to the request), marks the old ones superseded (never deleted), recalculates
  the day and writes `attendance.corrected` (old values, new values, reason) to the audit log. The employee gets an
  e-mail and an in-app notice.
- Day page (`/admin/days/{id}`, linked from the employee profile): every record including superseded ones, the full
  change history (who, when, old, new, why) and a direct correction form (reason required).
- Authorised absence (reason + evidence note): counts like leave on the dashboard and in reports.

**Reports** (`view-reports`, Admin > Reports): daily, weekly, monthly attendance, late arrivals (minutes late),
absences, working hours, verification failures (scores only with `view-verification-details`). Filters: date range,
department, employee, status. Excel, CSV or PDF with title, filters and generation time; totals on screen and in the
file. Above 2,000 rows the export runs on the queue (Admin > Exports). Reports read `attendance_days`, the same
rows the dashboard and `attendance:close-day` use, so the numbers reconcile. Exports read the days 500 at a time and
**CSV is written row by row**, so memory stays flat even for a year of data: use CSV for very large ranges (XLSX
files are still built in memory by PhpSpreadsheet; PDF stops at 1,000 rows). Text that a spreadsheet would run as a
formula (starting with `=`, `+`, `-`, `@`) is exported with a leading apostrophe.

**Logs** (`export-logs`, Admin > Logs and export): attendance, verification attempts, GPS, audit, access, login and
security, export, correction requests. Each is a searchable, filterable, paginated table with CSV / XLSX / PDF
(PDF up to 1,000 rows) export of the current filters, plus **Export all logs**: one XLSX workbook, one sheet per
log, built on the queue with chunked queries. Download links are for the requester only and expire after 24 h;
`exports:prune` (hourly) deletes old files. Every export writes `export_logs`; every download writes `access_logs`.

| Log | HR Admin | Super Admin | Management |
|---|---|---|---|
| attendance, verification, GPS, corrections | view + export | view + export | no |
| audit, access, login/security, export | no | view + export (`export-sensitive-logs`) | no |

Exports never contain face templates or photo files (photo reference IDs only). Passwords, tokens, nonces and
secrets are masked. The login and security log records logins, failed logins (e-mail only), logouts, password resets,
lockouts, account creation, role changes and device revocations.

**Append-only**: log models throw on update/delete, no route can change a log (a test scans all routes), and
`database/sql/revoke_log_updates.sql` shows how to revoke UPDATE/DELETE on log tables for the MySQL app user.

**Queue worker needed** for exports and face re-checks: `php artisan queue:work` (supervisor in production).

## HR notifications (off by default)

Admin > Settings > **HR notifications** tells HR when a scan ends **pending** (face unclear, face service down, face
not registered, GPS / camera unavailable) or **rejected** (face mismatch, GPS invalid, liveness failed).

- **Right away**: one message per scan, sent from the queue. Scans pending only because the face service was down
  are re-checked first; HR hears about them after 10 minutes only if they are still pending.
- **One digest a day**: `attendance:alert-digest` runs at `NOTIFY_DIGEST_AT` (default 17:30) with the day's scans.
- **Send to**: active members of one role that has `review-attendance` (default HR Admin).
- **Max per employee per day** (default 1): more scans of the same person that day are not sent (still in the queue).
- Messages hold only name, employee ID, date, time, status and a link to the review queue. Never photos, templates,
  scores or coordinates. A notification problem never affects the scan (it is saved first, delivery is queued).
- Channels: `NOTIFY_CHANNELS=mail` (comma list; `database` stores them in-app too). Mail needs `MAIL_MAILER=smtp`.
  A WhatsApp / SMS provider can be added later as a notification channel class: see
  `app/Notifications/Contracts/TextMessage.php`. No provider or credentials are built in.
- Reviewers see a count of scans waiting for review next to **Review** in the top bar and on the dashboard tile.

## Appeals (off by default)

Admin > Settings > **Appeals** lets employees appeal a **pending or rejected scan** from **My attendance**: each such
scan shows "Appeal check-in at 08:55 (rejected face mismatch)" with a short reason box (5-1000 characters).

- Same rules as correction requests: one pending request per date, within `corrections.max_days_back` (31 days),
  every step in the audit log. Only the employee's own scans; verified or already-approved scans cannot be appealed.
- Appeals are correction requests (`requested_change = {"type":"appeal"}`, `attendance_record_id` = the scan), so they
  appear in **Admin > Corrections** with links to the day history and (for photo viewers) the photo comparison.
- **Approve**: if the scan is still in the review queue it is approved there (ReviewService); if HR had already
  rejected it, a correction at the scan's own time is added (old record superseded, day recalculated).
  **Reject**: needs a note; the scan itself is left as it was.
- The employee is told the decision in the app (database notification, "new" on the Correction requests tile) and
  by email when their address is valid. Messages and screens show date, scan type, time, decision and HR's comment
  only: never scores, photos or locations. A mail problem never fails HR's decision.

## Leave requests, leave types and the close-day dry run

- **Leave requests (off by default).** Admin > Settings > **Leave requests** lets employees ask for their own leave at
  **My leave** (`/my-leave`): type, dates (from up to `corrections.max_days_back` days ago), optional note. Requests
  that overlap a pending or approved leave are refused; an employee can withdraw only their own pending request.
  HR approves / rejects on **Admin > Leave records** as before (reason required, audited). Approved leave is
  `on_leave` in close-day, never `absent`.
- **Leave types.** Until HR adds a type (Leave records > Leave types) the built-in types (annual, sick, unpaid, other)
  are used exactly as before. Adding the first type copies the built-ins in, so each can then be switched off. Old
  leave records keep their type even if it is switched off.
- **Dry run.** `php artisan attendance:close-day --dry-run [--date=Y-m-d]` prints the counts and, per employee ID, the
  `day_status` close-day would write (plus open days that would become `missing_checkout`). It writes nothing and
  adds no audit entry. Nothing is backfilled automatically: past dates change only if you run close-day for them.

## Payroll export

Admin > **Payroll export** (HR Admin / Super Admin): per employee per pay period, days worked, late count and minutes,
absences, approved leave (by type), hours and overtime, as CSV or Excel. **Lock period** freezes the figures (who / when
recorded); unlocking needs a reason. Pay period start day and overtime threshold / multiplier are in Settings > Payroll;
no pay is calculated. Column layout, definitions and open questions: [docs/payroll-export.md](docs/payroll-export.md).

## Asset loans (laptops, cameras, phones)

Staff borrow company assets, an approver approves, admins manage stock. Same login as attendance.

**Who can do what** (Spatie permissions, see Admin > Access matrix):
- Every employee (all roles): browse `/assets`, borrow at `/borrow` (1 to 3 items), return or cancel at `/my-loans`, and use attendance.
- Super Admin and HR Admin approve and manage (permissions `approve-loans` + `manage-assets`): `/admin/loan-requests`,
  `/admin/loans` (history, filters, Excel/CSV export), `/admin/asset-dashboard`, return on behalf of staff,
  `/admin/assets` (add, edit, deactivate, delete, CSV import), `/admin/categories`. There is no separate approver role.

**Rules** (all in `app/Services/LoanService.php`):
- Max items held at the same time: `MAX_ITEMS_PER_USER` in `.env` (default 3, `config/loans.php`). Counted per day over pending + approved loans.
- An asset can't be booked twice for overlapping dates. An overdue item blocks new bookings until it is returned.
  The check runs in a transaction with row locks, and again when approving.
- Assets with loan history are deactivated, never deleted.

**Setup**
1. `php artisan migrate --seed` creates the tables, the 19 starting assets (`database/seeders/data/assets.csv`) and,
   outside production, `staff@example.test` (Employee) for testing.
   On an existing install: `php artisan migrate` then `php artisan db:seed --class=RolePermissionSeeder` and `php artisan db:seed --class=AssetSeeder`.
2. Mail: set `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` in `.env`.
3. Emails are queued (`QUEUE_CONNECTION=database`). Either run `php artisan queue:work` (Supervisor on a VPS), or rely on the
   per-minute cron below, which also works the queue on cPanel.
4. Cron (once per minute): `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`.
   `loans:remind` runs daily at 09:00 Asia/Kuala_Lumpur: due-tomorrow, due-today and overdue reminders (one per loan per day),
   then one overdue digest to approvers. Run it by hand with `php artisan loans:remind`.

Tests: `php artisan test --filter=AssetLoanTest`.

## R17: report delivery log, leave approval by email, Leave roster tab

**Report emails (Admin > Leave > Reports).** Each recipient now gets their own email (one queued job each), so one
refused address never stops the others and nobody sees the other addresses. Every email has a line in the
**Delivery log**: queued, sent (our mail server accepted it), retrying (refused once, tried again after 1 and 5
minutes) or failed (with the mail server's error text). **Send test to one address** (Super Admin) sends today's
report straight away, not through the queue, and shows the mail server's answer on the page. Address lists may be
separated by commas, semicolons, spaces or new lines.

**Leave approval by email.** A new leave request is emailed with the subject `HOD APPROVAL` to the HODs. The
"Review and sign" button opens a small page (no login, no menu): summary, signature box, comment, Approve / Reject
(reject needs a reason). When a HOD approves, `MANAGEMENT APPROVAL` goes to management; the first manager to approve
makes the leave Approved (leave board and attendance L days update as before) and the employee gets an email with the
leave form PDF. A rejection at either step makes it Rejected and the employee gets the reason. The first person to
decide each step wins; the other links then say "Already decided". Nobody is sent (or can approve) their own request,
and the HOD who approved is skipped at the management step. Links: random token (only a SHA-256 hash is stored),
signed URL, work once, expire after 2 days, 30 requests a minute per address. HR can still approve / reject in the
app (Review & sign) at any time; the leave form shows a status timeline and a **Resend email** button (reason
required). Every decision, resend and settings change goes to the audit log.

**Excel (both Excel buttons on the Attendance page and the 09:10 email; tabs Daily, Monthly, Leave roster).** "This table: Excel" uses the day the table shows for the Daily and Leave roster tabs; its CSV / PDF stay the plain table. Third tab **Leave roster** for the Daily tab's day: who is on
leave (type, from, to, working days), on a public holiday, on unpaid leave (no check-in or no check-out, red UL) and, for today,
"Not yet". UL is shown only for a working day that is over, from the Leave board "Counts from" date; today shows "Not
yet". Names sort A-Z ignoring upper / lower case and are numbered after sorting.

New settings (Admin > Settings > Leave approval by email; only a Super Admin can change them; both empty = off):

| Key | Default |
|---|---|
| `leave_hod_emails` | media3@bluedale.com.my, chang@bluedale.com.my |
| `leave_management_emails` | gilangeko70@gmail.com, annie@bluedale.com.my, lyndon@bluedale.com.my |

New cron line (cPanel > Cron Jobs, keep it, **once per hour**): an approver who has not decided after 24 hours gets
the email once more (new link; the old one then says a newer email replaced it).

    0 * * * * cd /home/bluedale2/smart-attendance && /opt/cpanel/ea-php82/root/usr/bin/php artisan leaves:approval-reminders >> /home/bluedale2/deploy-log.txt 2>&1

Migration `2026_12_17_000001_add_mail_deliveries_and_leave_approvals` only adds: tables `mail_deliveries` and
`leave_approval_tokens`, and 12 nullable columns on `leaves` (`hod_*`, `mgmt_*`: decision, email, name, signature,
decided_at, comment).

**Rollback.** Put back the previous files (rollback zip) and delete the new files listed in the upload steps. The new
tables and columns can stay: the old code never reads them. Leave requests made while R15 was live keep their HOD /
management details in those columns; after a rollback HR decides any still-pending ones in the app as before.

### R17 manual test checklist

1. Admin > Settings: "Leave approval by email" shows the two lists; as HR Admin the boxes are greyed out.
2. Admin > Leave > Reports: **Send test to one address** to lyndon@bluedale.com.my. The page says the mail server took
   it, and the Delivery log shows "sent". Check Lyndon's inbox **and spam**.
3. **Send now** (weekly leave): one line per person in the Delivery log; after the next queue minute all say "sent".
4. As a test employee, request leave. Mail to media@ and chang@ arrives with subject exactly `HOD APPROVAL`.
5. Open the button on an iPhone (Safari) and an Android phone (Chrome): sign with a finger, Clear works, the page
   does not scroll while signing. Press Approve without signing: it asks for a signature. Sign and approve.
6. Open the other HOD's email: the page says "Already decided".
7. `MANAGEMENT APPROVAL` arrives at the three management addresses with the HOD's name, time and signature.
8. One manager approves: the employee gets "Leave approved" with the PDF; the PDF shows both signatures. Leave board
   and the attendance month show L on those days. Another manager's link says "Already decided".
9. Request again and reject at HOD with a reason: the employee gets the reason; status Rejected.
10. Open a used link again: "You already approved / rejected". Edit one character of a link: "not valid".
11. Leave form (HR): the Status box shows Submitted / HOD / Management. Press **Resend email** without a reason: refused;
    with a reason: new email, and the old link says a newer email replaced it.
12. Attendance > Whole month: Excel: three tabs. Leave roster lists today's leave and "Not yet"; past days show red UL
    only from the "Counts from" date. "azhari" and "saffenaz" sort among the A and S names.

## R18: Leave roster tab = whole-year LEAVE SUMMARY; read-only view for HODs

The **Leave roster** tab (both Excel buttons on the Attendance page and the 09:10 email) is now the whole-year
**LEAVE SUMMARY** (same as Leave board > Whole year): every employee (owners left out), one column per month with
the leave dates and codes, then the balances. The one-day list is gone.

**HOD access** uses the existing **Management** role (no new role). Nobody has it until an admin gives it
(Admin > Employees > edit > Role). A Management user sees **Leave summary (whole year)** in the menu: view, Print
view and Excel, read only. Leave board, Rules, Carry over, leave approval in the app, Employees, Settings and the
other admin pages are refused. Approval emails are separate: Settings > Leave approval by email. The 09:10 Excel
goes to whoever is in the Reports recipient list.

## R19 (branch feature/r19-hod-info-delete): Management copy at the HOD step; Delete leave

- **HOD step:** "HOD APPROVAL" still goes to the HOD addresses (media3@, chang@), who sign. The Management addresses
  get a copy, "HOD APPROVAL (for your information)", with the request but no link: they cannot sign at this step.
  After a HOD approves, "MANAGEMENT APPROVAL" goes to Management to sign, as before. Reminders go to HODs only.
- **Delete leave:** a Super Admin sees **Delete leave** (reason required) on the leave form instead of Cancel leave.
  It cancels the leave: it drops off the leave roster, the board and the Excel, the attendance days are freed, and
  the reason goes to the audit log. The record stays (status "cancelled"). HR Admin keeps "Cancel leave".
- Any decision or cancel in the app (Delete, Cancel, employee Withdraw, HR approve / reject) closes every open
  HOD / Management link: it shows "no longer valid" (or "already decided"), and no reminder or next-step email follows.

## R20 (branch feature/r20-in-app-steps): two steps in the app too; print with attachments

- **Approve in the app = the waiting step.** While a leave is in the email flow, "Approve and sign" / "Not approved"
  on the leave form signs the HOD step first, then the Management step, exactly like the email links. The leave is
  approved only after Management. That step's addresses and any HR Admin / Super Admin may sign; the HOD who signed
  cannot sign Management too. Leave outside the email flow (recorded by HR, older requests) is decided once as before.
- **Leave board is called Leave roster** on screen (menu, tab, title, weekly email button). URLs are unchanged.
- **Print with attachments.** A leave with proof files shows "Print with attachments (n)" on the leave form: one PDF
  with the letter on page 1, then each attachment on its own page (photo fitted to the page; a PDF with its own
  pages, captioned). The same PDF goes with every HOD / MANAGEMENT APPROVAL email (and the information copy), so
  approvers see the MC before they sign, and with the approval email to the employee.
- **Download PDF** (leave form, Admin > Leave records "PDF", My leave): the same PDF with the attachments, saved as
  "Leave form - <name> - <date>.pdf".
- **Delete leave for good (Super Admin only).** Leave records: tick one or more and "Delete ticked" (one reason); or
  "Delete leave" on the leave form. The leave leaves the system: Leave records, leave roster, Excel and balances;
  approved days are freed on the attendance sheet, its email links, MC files and signatures are deleted. The audit
  log keeps employee, type, dates, status and the reason. HR Admin keeps "Cancel leave" (record kept as Cancelled).
- **Admin > Leave tabs:** the Whole year tab is gone; the Leave roster page has Print and Excel. HODs with the
  Management role still see their read-only "Leave summary (whole year)".
- **Remember me** on the login page, ticked by default, **for employees only, up to 30 days**: that device stays
  signed in (no 12-hour limit) until the 30-day cookie expires, Logout or a password change. Untick it on a shared
  phone. HR Admin and Super Admin never stay signed in: their 12-hour sign-in and idle logout always apply.
- **Leave PDF:** the merge uses FPDI 2.6.12 / FPDF 1.9.0
  shipped in `resources/lib` (vendor/ untouched). The free FPDI cannot read some PDFs (compressed cross-reference,
  encrypted): those get a page with the file name saying to print it from the app.
- **Unpaid leave (UL) = no check-in OR no check-out**, decided as soon as the working hours end (the schedule's end
  time, today too; no schedule: from the next day). A check-in with no check-out after the end time shows UL on the
  dashboard, My attendance, the Excel (red UL), Reports, the leave roster and the weekly email. HR excuses a day with a
  correction (add the check-out) or an authorised absence. Nothing stored is rewritten.
- **Payroll: column "UL (no check-in / check-out)"** (export column `ul_days`, added at the end) with the same rule,
  for HR to review before locking. Locked pay periods keep their saved figures; periods locked before R20 show it empty.
- **Leave #6 fix (Annie could not delete):** the R19 "Delete leave" button only cancelled the leave (it stayed in Leave
  records as Cancelled) and the page then hid the result message. Now Delete removes it for good and shows
  "Leave deleted..." on Leave records.

## On-site GPS test (do this before go-live)

Use the phones employees really use (at least one iPhone and one Android). Wi-Fi on, Location "precise" on.

1. [ ] Stand exactly at the office entrance. In Admin > GPS calibration record 20 readings and use
       "Save office point" (reason: "Office point set at entrance").
2. [ ] Record 20 readings at each of 5 points, writing down the spot name each time:
       1. entrance, 2. reception / lobby, 3. the desk area furthest from the entrance,
       4. next to a window, 5. a spot inside with no windows (pantry, stairwell or toilets).
3. [ ] For each point note the max "Distance from office point" and the max accuracy.
4. [ ] Pick the radius: the largest distance among the points people must be able to scan from, plus a few metres.
       Pick max accuracy: the 90th percentile accuracy the page recommends at the worst point you still want to accept.
5. [ ] Check one spot just outside the building (car park, road). It must come out **above** the radius,
       otherwise the radius is too large or GPS is too weak indoors.
6. [ ] If 5 m cannot be met indoors (common: indoor GPS is often 10-30 m off), agree the real radius with management,
       or plan an NFC/Bluetooth fallback (Phase 9).
7. [ ] Apply the chosen values with a reason, then do a real check-in and check-out at the desk area.

### HR access

HR Admin has the same permissions as Super Admin (sees everything). Only a Super Admin can edit a Super Admin account.

HR never gets `view-face-data`, whatever the toggle says.

## Assumptions to confirm

- Working hours 09:00-18:00, Mon-Fri, 10 minutes grace (edit in Admin > Work schedules)
- Check-out strictness default: full (GPS + face + liveness from Phase 3-5)
- HR Admin does not see attendance photos or face data by default
- Time zone Asia/Kuala_Lumpur (APP_TIMEZONE in .env)
- Database: SQLite for development. For production switch DB_* in .env to MySQL.

## Known limits

This code was written without being able to install Laravel or run the tests in the build environment
(package registry blocked). PHP syntax was checked, but run `php artisan test` first and send any failure
to Claude Code or Claude to fix before continuing with Phase 3.

## Deploy on cPanel (shared hosting)

No Docker or Python needed: face recognition runs in the employee's browser (`FACE_DRIVER=browser`, models in
`public/models/face/v1`, ~7 MB, cached for a year by the browser and the service worker; a model change goes into a
new folder, see `resources/js/face-camera.js`) and the server compares the face codes.

1. **PHP**: cPanel > Select PHP Version: 8.2 or newer, with the `gd`, `pdo_sqlite`, `mbstring`, `openssl`, `fileinfo` extensions.
2. **Upload** the project (with `vendor/` and `public/build/`: run `composer install --no-dev` and `npm run build` locally first)
   to a folder outside `public_html`, e.g. `/home/USER/smart-attendance`.
3. **Domain**: point the domain / subdomain document root to `/home/USER/smart-attendance/public`. Never to the project
   folder itself (that would expose `.env` and the database).
4. **Settings**: copy `.env.production` to the server as `.env`, fill in the TODO lines (domain, mail account).
5. **HTTPS**: cPanel > SSL/TLS Status > run AutoSSL. The camera and GPS only work on https.
6. **Terminal** (cPanel > Terminal, in the project folder):

       php artisan migrate --force
       php artisan db:seed --force          # creates the admin accounts, prints the first password
       php artisan storage:link
       php artisan config:cache && php artisan route:cache && php artisan view:cache
       php artisan attendance:security-check

7. **Cron** (cPanel > Cron Jobs), every minute. It also works the queue, since shared hosting has no queue worker:

       * * * * * cd /home/USER/smart-attendance && php artisan schedule:run >> /dev/null 2>&1

8. **Backups**: copy `database/database.sqlite` and `storage/app/private` somewhere else daily (cPanel Backup or `scripts/backup.sh`).
9. **SQLite tuning (recommended)**: app, sessions, cache and queue share one SQLite file, so busy mornings can hit
   "database is locked". Add to `.env`, then `php artisan config:cache`:

       DB_JOURNAL_MODE=WAL      # readers no longer block the writer
       DB_BUSY_TIMEOUT=5000     # wait at most 5 s for a lock, then fail with "database is locked"
       DB_SYNCHRONOUS=NORMAL    # optional; safe with WAL, faster writes

   Unset (the default) keeps PHP's own behaviour: PDO waits up to **60 s** for a lock (PRAGMA busy_timeout = 60000),
   so a busy morning shows up as scans that hang for many seconds, not as errors. Set DB_BUSY_TIMEOUT=5000 together
   with WAL (with WAL, readers no longer wait for the writer, so 5 s is rarely reached). WAL needs a local disk (not NFS) and creates
   `database.sqlite-wal` / `-shm` next to the database: back up all three files together, or run
   `sqlite3 database.sqlite ".backup copy.sqlite"`. To undo: remove the lines, `config:cache`, then
   `sqlite3 database/database.sqlite "PRAGMA journal_mode=DELETE;"` (WAL mode is stored in the file).
10. **Old logs**: `php artisan logs:scrub` reports embedding vectors left in `storage/logs` by older versions
    (counts only). `--apply` keeps a `.bak` copy of each changed file and redacts the original; delete the `.bak`
    files once checked, since they still hold the leaked data.
