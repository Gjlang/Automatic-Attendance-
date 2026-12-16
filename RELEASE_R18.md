# Release R18: Leave roster = whole-year LEAVE SUMMARY, read-only view for HODs

On top of R17 (commit b0e195f, tag r17). No database migration, no new cron line, no new setting.
No JS/CSS change (the public build is the same as R17).

## What changes

### Everyone who gets the attendance Excel
- The third tab, **Leave roster**, is now the whole-year **LEAVE SUMMARY**, the same sheet as Leave board > Whole year.
  It shows every employee (Annie and Lyndon left out), one column per month with leave dates and codes (for example
  "14 & 15 - AL"), then the balance columns. The one-day list is removed.
- Same for both Excel buttons on the Attendance page and the 09:10 email. Tabs stay Daily, Monthly, Leave roster.

### HODs (existing Management role, no new role)
- Nobody has the Management role until an admin gives it: Admin > Employees > edit > Role > Management.
- A Management user can:
  - open **Leave summary (whole year)** from the menu, change the year, use Print view and download its Excel;
  - see the Attendance dashboard (all employees), its print and exports, and the employees' attendance pages;
  - see Reports and export them, and download their own exports;
  - check in / out and use My leave like any employee.
- A Management user cannot:
  - edit the leave board, its Rules, "Counts from" or Carry over;
  - approve, reject or edit leave in the app (approval is by email only, see below);
  - open Employees, Leave admin, Leave > Reports / Delivery log, Settings, Holidays, Schedules, Payroll, Logs,
    Loans, Assets, Face / photos or Privacy.
- Who gets approval emails does not depend on the role: Admin > Settings > Leave approval by email (Super Admin).
- HODs keep getting the 09:10 Excel by email if their address is in the Reports recipient list.

## Files (app root)
- Changed: `app/Exports/AttendanceWorkbook.php`, `app/Exports/LeaveYearExport.php`,
  `app/Http/Controllers/Admin/LeaveBoardController.php`, `app/Services/AttendanceExcelService.php`,
  `app/Services/LeaveBoardService.php`, `resources/views/admin/leave-board/_tabs.blade.php`,
  `resources/views/layouts/navigation.blade.php`.
- Deleted: `app/Exports/AttendanceLeaveRosterExport.php` (must be deleted on the server too).

## Checks
- Full test suite green. A Management user gets the whole-year page, print and Excel (200) and is refused (403) on
  Leave board, Rules, Carry over, Leave admin, Employees, Settings, Holidays, Schedules, Payroll and Logs.
- Known risk unchanged from R17: composer audit advisories (Laravel, Carbon, Guzzle), shipped as is.
