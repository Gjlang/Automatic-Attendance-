# Release R19: Management copy at the HOD step, Delete leave, links closed on cancel

On top of R18 (commit 6ff1270, tag r18). No database migration, no new cron line, no new setting, no CSS/JS change.

## What changes
- **HOD step:** "HOD APPROVAL" still goes to the HOD addresses (media3@, chang@), and only they can sign it.
  The Management addresses (gilangeko70@gmail.com, annie@, lyndon@) also get a copy, "HOD APPROVAL (for your
  information)", with the request details but no link and no token, so they cannot sign at this step. After a HOD
  approves, "MANAGEMENT APPROVAL" goes to Management to sign, as before. Reminders go to the HODs only.
- **Delete leave (Super Admin only):** on the leave form a Super Admin sees **Delete leave** (reason required)
  instead of Cancel leave. It cancels the leave: it disappears from the leave roster, the board and the Excel, the
  attendance days are freed, and the reason goes to the audit log. The record stays with status "cancelled".
  HR Admin keeps "Cancel leave".
- **Links closed:** when a leave is deleted, cancelled, withdrawn by the employee, or approved / rejected in the app
  while it waits for the HOD or Management, every open email link stops working at once. A cancelled leave's link
  says "This leave request was cancelled. This link is no longer valid." No reminder and no MANAGEMENT APPROVAL email
  follows.

## Files (app root)
`app/Http/Controllers/LeaveFormController.php`, `app/Mail/LeaveApprovalMail.php`,
`app/Services/LeaveApprovalService.php`, `app/Services/LeaveService.php`,
`resources/views/leaves/form.blade.php`, `resources/views/mail/leave-approval.blade.php`. No new or deleted files.

## Checks
- Full test suite green, including: cancel / delete while waiting for HOD and for Management closes every link,
  the link page says "no longer valid", signing is refused, no reminder and no Management email are sent; the
  information copy has no link and no token (tokens exist only for the HOD addresses).
- Known risk unchanged: composer audit advisories (Laravel, Carbon, Guzzle), shipped as is.
