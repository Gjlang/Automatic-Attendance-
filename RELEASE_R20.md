# Release R20: two steps in the app, leave PDF with attachments, permanent delete, UL rule, Remember me

On top of R19 (commit d6f2006, tag r19). No database migration, no new cron line, no new setting, no CSS/JS change.
Routes changed (PDF download, delete), so route:cache is needed; config is unchanged.

## What changes
- **Approve in the app follows the two steps.** "Approve and sign" on the leave form signs the waiting step: HOD
  first, then Management, like the email links. The leave is approved only after Management. That step's addresses
  and any HR Admin / Super Admin may sign; the HOD who signed cannot sign Management too.
- **"Leave board" is called "Leave roster"** on screen. URLs are unchanged.
- **Leave PDF with attachments:** letter on page 1, then each attachment (MC photo, PDF) on its own page(s).
  It is used by "Print with attachments", "Download PDF" (leave form, Leave records, My leave) and is attached to
  every HOD / Management / for-your-information approval email. PDFs the built-in reader cannot open get a page
  saying to print them from the app. The PDF library (FPDI / FPDF, MIT) is shipped in `resources/lib`; vendor/ is
  not touched.
- **Delete leave for good (Super Admin only):** on the leave form, or tick several on Leave records and "Delete
  ticked". Reason required, in the audit log. The leave, its open email links, its attachments and signatures are
  removed; the leave roster, Excel and balances no longer count it. HR Admin keeps "Cancel leave".
- **Leave #6 (Annie could not delete):** in R19 "Delete leave" only cancelled the leave, so it stayed in Leave records
  as "Cancelled", and the page then hid the result message. Fixed by the real delete above; regression test added.
- **Whole year tab removed;** the Leave roster page has Print and Excel. Management keeps its read-only
  "Leave summary (whole year)".
- **Unpaid leave (UL) = no check-in OR no check-out**, decided once the schedule's end time has passed (today too).
  Shown on the dashboard, My attendance, Excel, Reports, Leave roster and the weekly email.
- **Payroll:** new column "UL (no check-in / check-out)" (export column 23 `ul_days`, added at the end) for HR to
  review before locking. Locked pay periods keep their saved figures; periods locked before R20 show it empty.
- **Remember me:** employees only, up to 30 days (ticked by default; untick on a shared phone). HR Admin and Super
  Admin never get it: 12-hour sign-in and idle logout as before.

## Checks
- Full test suite green (663 tests), including: two steps in the app, PDF pages (photo, PDF, unreadable PDF, missing
  file), emails carry the PDF, Annie deletes the leave she approved (message shown, files / links / balance cleaned),
  bulk delete, UL after the end time (dashboard, reports, payroll, locked period unchanged), Remember me per role
  and 30-day cookie.
- npm build unchanged (app-WJkap9CG.css, app-BAMQUAeI.js): no public zip.
- Not verified on the server or a real phone: the approval emails with the PDF, phone photos taken sideways (EXIF
  rotation is not applied, a photo may appear rotated), Remember me on a real phone.
