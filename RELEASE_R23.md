# Release R23: editable leave roster, check-out lock with Emergency Leave, "ID - Name" emails, simpler menus

On top of R22 (commit 8c52740, tag r22). ONE database migration (adds one empty column), new CSS/JS (public zip),
view and route changes. No new cron line, no new setting, no config change.

## What changes
1. Leave roster (Attendance > Leave roster)
   - Opens as a tidy read-only sheet. **Edit roster** shows the boxes; **Done editing** goes back.
   - Month boxes are the real leave records, past months and years too: type e.g. `15 - AL`, `16, 19 & 20 - MC`,
     several types separated by `;`. Saving creates approved leave; removing a day cancels or shortens the leave.
     Leave records, balances, Print, Excel and attendance follow. Red UL under a box = unpaid days from attendance.
   - Refused (nothing saved): weekends / holidays, unknown codes, days inside a pending request, your own row.
   - ↑ ↓ next to a name moves the row inside its company; Print and Excel use the same order
     (new column `users.roster_order`).
   - Every save asks for a reason; each change goes to the audit log.
2. Check-out is not possible before the end of the working hours (18:00 office schedule), for every role
   (Employee, HR Admin, Super Admin, Management). The scan page shows "Check-out opens at 18:00".
3. Emergency Leave: before 18:00 the scan page has an **Emergency leave** button (only when "Leave requests" is
   switched on in Settings). It opens My leave with type Emergency leave and today's date; the document may follow
   later. HOD approves, then Management (same emails as other leave). Once approved, the employee can check out.
   It counts as 1 day EL.
4. Emails name the employee as "Employee ID - Name" in the subject and the text (leave approval, leave updates,
   weekly leave monitor, daily attendance report, alerts, loans, corrections, appeals).
5. Simpler menus
   - Leave tabs: only Leave records and Leave roster. Leave types (own page), Leave rules, Leave reports and SOP
     videos moved to **Settings** (tabs at the top of the Settings page).
   - Leave records: filters first, then a **+ Record leave** button that opens the form, then the list.
   - Top menu Attendance: Attendance dashboard, Leave records, Leave roster, Reports, Payroll export, Corrections.
   - Top menu Settings: Settings, **People** (Employees | Departments | Work schedules | Holidays as tabs; the
     People menu is gone), Privacy officer, GPS calibration, Liveness test lab, Office QR code, **Check photos**,
     Logs and export.
   - Home: SOP videos under Attendance; "Correction & appeal" tile for staff; one "Review & corrections" tile for
     HR (tabs Review queue | Corrections); one Leave records tile; no People / Settings and privacy / Check photos
     sections (they are in the top menu). **Privacy** is in the account menu (top right, under Profile).

## Database
`2026_12_18_000001_add_users_roster_order`: `alter table "users" add column "roster_order" integer null`.
Additive only; existing rows get NULL (= A-Z after the ordered ones). Nothing changed or deleted.

## Files
App root: see MANIFEST.txt (app/, database/migrations/, resources/, routes/). New files:
`database/migrations/2026_12_18_000001_add_users_roster_order.php`, `resources/views/admin/_people-tabs.blade.php`,
`resources/views/admin/_review-tabs.blade.php`, `resources/views/admin/_settings-tabs.blade.php`,
`resources/views/admin/leave-types.blade.php`. No deleted files.
Public: `build/manifest.json`, `build/assets/app-DqeGYhQ9.css`, `build/assets/app-YpGQVd5c.js`
(face-api file unchanged).

## Caches
view:cache, route:cache (new route `admin/leave-types`), queue:restart (mails and notifications changed).
config:cache is not needed (no config change).

## Checks
- Full test suite green (677 tests), incl. new R23EmergencyLeaveTest and R23LeaveRosterTest.
- npm build repeatable (views compiled first): app-DqeGYhQ9.css, app-YpGQVd5c.js.
- Not checked on the live server, a phone, or with real emails.
