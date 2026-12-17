# Payroll export

Admin > **Payroll export** (HR Admin and Super Admin: permission `manage-employees`). One row per employee per pay
period, as CSV or Excel. No pay is calculated and nothing is sent to a payroll vendor: the file is the hand-over.

## Pay period

Settings > Payroll > *Pay period starts on day* (1-28, default 1). A period runs from that day to the day before it in
the next month: start day 26 gives 26 Nov - 25 Dec. The screen lists the current period and the 11 before it.

## Locking

- **Lock period** stores the figures as they are at that moment (who and when are recorded and audited). From then on
  the screen and every export of that period return those stored figures, even if attendance is corrected later.
- If attendance changes after locking, the screen says so. The export still uses the locked figures.
- **Unlock** needs a reason (audited). The old lock stays in the lock history; lock again to store fresh figures.
- Locking does **not** block corrections, reviews or close-day for those dates (see questions below).

## File layout (stable contract)

- Line 1 is the header row with the column names below, in this order. No title, filter or total rows.
- One row per employee: every active employee who can check in, plus anyone else with attendance in the period.
  Sorted by name.
- Counts and minutes are whole numbers. Hours are decimals with two places and a `.` decimal point (`7.50`).
- Dates are `YYYY-MM-DD`; `locked_at` is `YYYY-MM-DD HH:MM:SS` in the app timezone.
- Text starting with `=`, `+`, `-`, `@` is prefixed with `'` so spreadsheets do not run it as a formula.
- Columns are never renamed, removed or reordered. New columns, if any, are added at the end.

| # | Column | Meaning |
|---|--------|---------|
| 1 | `period_start` | First day of the pay period |
| 2 | `period_end` | Last day of the pay period |
| 3 | `employee_id` | Employee ID from the employee record (may be empty) |
| 4 | `name` | Employee name |
| 5 | `department` | Department name (may be empty) |
| 6 | `days_worked` | Days with status present, late or missing check-out |
| 7 | `late_count` | Days with status late |
| 8 | `late_minutes` | Sum over late days of minutes from the scheduled shift start to check-in (same as the Late report) |
| 9 | `absent_days` | Days with status absent (unexcused) |
| 10 | `approved_leave_days` | Working days recorded as on leave (approved leave) |
| 11 | `leave_days_by_type` | Those days per leave type, e.g. `annual:2;sick:1` (`unknown` if the leave was later cancelled) |
| 12 | `authorised_absence_days` | Days HR marked as authorised absence |
| 13 | `holiday_days` | Working days that were a public / department holiday |
| 14 | `pending_review_days` | Days still waiting for HR review: resolve these before locking |
| 15 | `missing_checkout_days` | Days with a check-in but no check-out (counted in `days_worked`, no hours) |
| 16 | `work_minutes` | Total worked minutes (check-in to check-out, minus breaks) |
| 17 | `work_hours` | `work_minutes` / 60, two decimals |
| 18 | `overtime_minutes` | Sum over days of minutes worked above the daily threshold (Settings, default 480) |
| 19 | `overtime_hours` | `overtime_minutes` / 60, two decimals |
| 20 | `overtime_multiplier` | Multiplier from Settings (default 1.5), passed on as-is; not applied |
| 21 | `locked` | `yes` if the figures come from a lock, else `no` |
| 22 | `locked_at` | When the period was locked (empty if not locked) |
| 23 | `ul_days` | Unpaid leave (UL) days: working days with no check-in, or a check-in but no check-out once the schedule's end time has passed (R20). Overlaps `absent_days` and `missing_checkout_days`; HR reviews it before locking. Empty for periods locked before R20 |

Day statuses come from `attendance_days` as written by check-in / check-out and `attendance:close-day`, the same data
the dashboard and Reports use. Days not yet closed (close-day has not run, or the shift is not over) are not counted.

## Assumptions

- Overtime is per day (above the threshold on that day), not per week, and does not depend on the shift length.
- Lateness is measured from the scheduled start, not from start + grace (grace only decides whether a day is late).
- A night shift belongs to the date it started.
- Holidays and leave on non-working days are not counted (close-day records nothing on days off).
- Changing the period start day moves future periods only; locked periods keep the dates they were locked with.

## Questions for the payroll owner

1. Which payroll system imports this file, and does it need a fixed column order, a different delimiter (`;`) or a
   specific encoding? (Today: comma, UTF-8.)
2. Is overtime daily, weekly (e.g. above 40 h) or both? Are weekend / holiday hours paid at a different rate?
3. Which leave types are paid and which are unpaid? Should unpaid leave be its own column?
4. Should late minutes count from the shift start or from start + grace, and is there rounding (e.g. per 15 minutes)?
5. How should missing check-outs and days still pending review be treated: unpaid, paid at the scheduled hours, or
   held until resolved?
6. Should a locked period block attendance corrections for its dates, or is "export uses the locked figures" enough?
7. Is the employee ID the key the payroll system matches on? Some employees may not have one yet.
