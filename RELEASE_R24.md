# Release R24: BASS name and logo, direct Management approval, UL fix, archived staff removed, SOP fines

On top of R23 (commit 07dec3d, tag r23). NO database migration. App files, new CSS/JS, and public files
(logo icons, favicon, service worker). One manual edit in the server's .env (the new name).

## What changes
1. **New name: BASS Bluedale Attendance System.** Set once in the server's `.env` (`APP_NAME`); every page title,
   the header, emails (subject text and sender name), PDFs, printouts and Excel files use it. The phone home-screen
   label is "BASS".
2. **Logo instead of the check mark** for the app icon (phone home screen) and the browser tab icon. The service
   worker cache is renewed (`app-shell-v3`) so installed phones pick up the new icon.
3. **Super Admin can approve leave directly, without the HOD.** On a leave form still waiting for the HOD, a Super
   Admin sees "Approve directly (skip HOD), sign". It is the final approval: the HOD's email link stops working,
   the employee gets the usual approval email. On the form and the PDF the HOD box says "Not needed: Management
   approved directly". Audit log: `leave.management_approved` with `hod_skipped`. HR Admin cannot do this.
4. **UL (no check-out) can be corrected.** Attendance > Change status > Present (or Late) on a past day with a
   check-in but no check-out now sticks: the day stops being unpaid leave in the attendance table, Excel, payroll
   UL count and the leave roster (all computed, nothing else to fix). Setting it back to "Missing check-out" makes
   it UL again and never reopens the day for scanning. Each row also has **Edit check-in / out time** (opens the
   day page, where the real check-out time can be entered). Days in a locked pay period are not changed.
5. **Archived (deleted) employees are gone** from the attendance table, its Excel and the leave roster, old months
   too. Payroll still counts them up to their archive date (a leaver's last month is still paid).
6. **Leave records easier to read:** bigger text; each record starts with "Department - Employee ID - Name ›
   Leave type", then dates, working days, status and approver on the next line.
7. **Leave roster UNPAID column** now also counts unpaid leave (Unpaid Leave, UL/MC, UL/EL) as soon as it is
   applied for (pending or approved), not only the days without check-in / check-out.
8. **Leave records list:** pending forms waiting for the HOD also show **Approve directly (skip HOD)** for Super
   Admin (opens the form at the signature box).
9. **New leave form design** (screen, print and the emailed PDF): one A4 page, clean layout without heavy boxes,
   applicant / HOD / Management signatures side by side with a coloured status, balance as four figures.
10. **My leave:** the key holder field now reads "Office key holder (keeps the office key while you are away)".
11. **SOP page: red RM10 fine warning** at the top (call the HOD first when not feeling well; leave form not
   submitted; image / proof not sent).

## Database
No migration. Item 4 stores the existing text column `attendance_days.status` as `confirmed` for days HR confirmed
by hand.

## Caches
route:cache (routes/web.php changed: manifest), view:cache, queue:restart (leave approval code changed),
config:clear (only so the new APP_NAME is read if the config was ever cached; harmless otherwise).

## Checks
- Full test suite green (680 tests), incl. new tests for direct approval, the UL correction, archived staff and the UNPAID column.
- Not checked on the live server, a phone, or with real emails.
