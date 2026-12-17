# Release R21: printed pages show "Employee ID - Name"

On top of R20 (commit d7d631b, tag r20). No database migration, no new cron line, no new setting, no CSS/JS change,
no route or config change.

## What changes
- Printed pages name each employee as "Employee ID - Name" (e.g. "BM/001 - Aisha"); someone without an employee ID
  shows the name only:
  - Monthly attendance print: one column "Employee ID - Name" (the separate ID column is merged into it).
  - Leave roster / Leave summary (whole year) and its print.
  - Leave form (screen and print) and the leave PDF (download and approval emails): applicant, key holder and
    the "Submitted" line. The download is named "Leave form - BM-001 - Aisha - 14 Dec 2026.pdf" ("/" becomes "-").
  - Assets & Loans page: borrower and loan request lines.
- Not changed: Excel files (they already have an Employee ID column), approvers' typed names in the signature boxes,
  the QR print.

## Files (app root)
`app/Http/Controllers/LeaveFormController.php`, `app/Models/User.php`,
`resources/views/admin/attendance/print.blade.php`, `resources/views/admin/leave-board/_sheet.blade.php`,
`resources/views/admin/loans/page.blade.php`, `resources/views/admin/loans/partials/loan-table.blade.php`,
`resources/views/leaves/_timeline.blade.php`, `resources/views/leaves/form-pdf.blade.php`,
`resources/views/leaves/form.blade.php`. No new or deleted files.

## Checks
- Full test suite green (664 tests), including the monthly print header / row and the leave form, PDF file name
  and roster print with an employee ID containing "/".
- npm build unchanged (app-WJkap9CG.css, app-BAMQUAeI.js): no public zip.
