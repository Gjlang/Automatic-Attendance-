# Smart Attendance: Release R17

Built on R14 (commit `4ecf990`, the version on the server). R17 includes the "Counts from" update (never installed
separately) and all the R15 work: leave approval by email, report email delivery log, three-tab attendance Excel.
Package: `D:\release-out\upload8\`. The app has no version label on screen, so none was added.

## What is new

### Employee
- After sending a leave form, the message says it was emailed for approval (HOD first, then management).
- When the leave is approved, the "Leave approved" email has the signed leave form attached as a PDF.
- When it is rejected (by a HOD or by management), the email gives the reason.

### HR Admin
- **Leave approval by email.** A new leave request goes to the HODs with the subject **HOD APPROVAL**. The button
  "Review and sign" opens a small page (no login) where they sign with a finger or mouse and approve, or reject with
  a reason. After a HOD approves, **MANAGEMENT APPROVAL** goes to management with the HOD's name, signature and time.
  The first manager to approve makes the leave Approved; the leave board and attendance (L days) update as before.
  The first person to decide each step wins; the other links say "Already decided".
- Nobody is sent, or can approve, their own leave. The HOD who approved is skipped at the management step.
- The leave form shows the HOD box and a Management box with their signatures, plus a **Status** timeline
  (Submitted, HOD, Management) and a **Resend email** button (a reason is required).
- HR can still approve or reject in the app (Review & sign) at any time; that ends the email step.
- Approvers who have not decided after 24 hours get the email once more.
- **Attendance Excel** (both Excel buttons on the Attendance page and the 09:10 email) has three tabs, in this order:
  **Daily, Monthly, Leave roster**. The Leave roster is the whole-year **LEAVE SUMMARY** (same as Leave board >
  Whole year): every employee, one column per month with the leave dates and codes (AL, MC, UL...), then balances.
- **UL** (unpaid leave, no check-in) shows only for a working day that is over, and only from the "Counts from"
  date on Leave board > Rules. Today shows "Not yet".
- Names are sorted A to Z ignoring capital letters (azhari and saffenaz no longer end up at the bottom) and are
  numbered after sorting.
- **Report emails** (weekly leave, daily attendance): each person gets their own email, so one refused address no
  longer affects the others. Admin > Leave > Reports has a **Delivery log** (queued / sent / retrying / failed, the
  time and the mail server's error).

### Super Admin
- Admin > Settings > **Leave approval by email**: the HOD and Management addresses (only a Super Admin can change
  them; leave both empty to switch email approval off).
- **HOD access to the roster:** give a HOD the existing **Management** role (Admin > Employees > edit > Role).
  They then see **Leave summary (whole year)** in the menu and can download its Excel, read only (no editing,
  no rules). Who gets approval emails is separate: the HOD / Management addresses above.
- Admin > Leave > Reports: **Send test to one address** sends today's report at once and shows the mail server's answer.

## Migration (adds only)

`2026_12_17_000001_add_mail_deliveries_and_leave_approvals`
- new table `mail_deliveries` (one row per email per person)
- new table `leave_approval_tokens` (the approval links; only a SHA-256 hash of each link is stored)
- 12 new empty columns on `leaves`: `hod_decision`, `hod_email`, `hod_name`, `hod_signature`, `hod_decided_at`,
  `hod_comment`, `mgmt_decision`, `mgmt_email`, `mgmt_name`, `mgmt_signature`, `mgmt_decided_at`, `mgmt_comment`

Nothing is changed or deleted. Safe on SQLite 3.7.17 (plain CREATE TABLE / CREATE INDEX IF NOT EXISTS / ALTER TABLE ADD COLUMN).

## New settings

| Key | Default | Who can change |
|---|---|---|
| `leave_hod_emails` | media3@bluedale.com.my, chang@bluedale.com.my | Super Admin |
| `leave_management_emails` | gilangeko70@gmail.com, annie@bluedale.com.my, lyndon@bluedale.com.my | Super Admin |

## New cron line (permanent, once per hour)

    0 * * * * cd /home/bluedale2/smart-attendance && /opt/cpanel/ea-php82/root/usr/bin/php artisan leaves:approval-reminders >> /home/bluedale2/deploy-log.txt 2>&1

The existing permanent lines stay: queue:work every minute, reports:weekly-leave (0 9 * * 1),
reports:daily-attendance (10 9 * * 1-5).

## Known limitations

- Leave requests already pending before R17 are not emailed. HR decides them in the app, or presses **Resend email**
  on the leave form to start the email approval for one of them.
- HR and Super Admins still also get the usual "New leave request" email, so Annie gets that email and later
  MANAGEMENT APPROVAL too.
- A reminder sends a new link; the link in the first email then says a newer email replaced it. Links expire after 2 days.
- "This table: Excel" now gives the three-tab file (for the day shown in the table). The plain table list is still
  available as CSV or PDF.
- `composer audit` reports advisories in Laravel 12.75, Carbon 3.15.1 and Guzzle 7.17.2 (from before R17). Most do not
  apply to this app; one (memory use in validation messages) could be used to slow the site down. Planned as a separate
  small release that updates `vendor/` (Laravel 12.77 or newer). Until then: keep `TRUSTED_PROXIES` unset in `.env`
  unless there is a real proxy.
- The page security policy still allows inline styles and the bunny.net font CDN, as in R14; R17 adds no inline code.

## Manual test checklist (after deploy)

1. **Phone check-in:** on a real phone, scan the office QR, check in with face and GPS; check out later.
2. **Leave form with proof:** as an employee, send sick leave with a photo of the MC. The message mentions the HOD email.
3. **HOD email:** media3@ and chang@ receive a mail with subject exactly `HOD APPROVAL`. On an iPhone (Safari) and an
   Android phone (Chrome), tap "Review and sign": sign with a finger (the page does not scroll), try Clear, press
   Approve. Approve without a signature is refused. The other HOD's link now says "Already decided".
4. **Management email:** gilangeko70@gmail.com, annie@ and lyndon@ receive `MANAGEMENT APPROVAL` with the HOD's name,
   time and signature. One approves; another manager's link says "Already decided".
5. **Employee confirmation:** the employee receives "Leave approved" with the PDF; the PDF shows both signatures.
   The leave board and the attendance month show L for those days.
6. **Reject:** send another request and reject it at HOD with a reason; the employee gets the reason; status Rejected.
7. **HR timeline:** open the leave form as HR: the Status box shows each step. "Resend email" without a reason is
   refused; with a reason a new mail goes out.
8. **Excel, 3 tabs:** Attendance > both Excel buttons: tabs Daily, Monthly, Leave roster; names A to Z ignoring
   capitals; Annie and Lyndon are not in the rows. Leave roster tab = LEAVE SUMMARY - <year> with all employees.
   Log in as a Management user: Leave summary (whole year) opens; Leave board itself is refused.
9. **UL rules:** a past working day without check-in after the "Counts from" date shows red UL; before it, blank;
   today shows "Not yet".
10. **Report emails:** Admin > Leave > Reports > Send test to one address > lyndon@bluedale.com.my: the page says the
    mail server took it. Then Send now (daily attendance): the Delivery log shows one line per person, all "sent"
    after the next queue minute. Ask Lyndon to check inbox and spam.
11. **Loans:** request a loan, approve it from the email, report the return, confirm the return.
12. **/health:** open https://smart.attendance.bluedale.com.my/health: status OK.

## If Lyndon still gets nothing (cPanel, mail side)

Email > Track Delivery (search lyndon@); the hr@ inbox for "Mail delivery failed" replies; Email > Email
Deliverability (SPF and DKIM "Valid"); Email > Email Routing ("Remote Mail Exchanger" if bluedale.com.my mailboxes
are read elsewhere); Lyndon's spam / junk / quarantine.

## Rollback

Extract `rollback-app8.zip` into the app root and `rollback-public8.zip` into both build folders: that restores the
exact R14 files. Then delete the files in `ROLLBACK-DELETE-LIST.txt`, delete the hourly reminder cron line, and
rebuild the caches. The new tables and columns stay (the R14 code never reads them). Do not put back the database
copy unless the migration itself failed; that would lose leave requests made since.
