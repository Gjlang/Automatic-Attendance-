# Release R22: Excel shows "Employee ID - Name", readable header and total labels

On top of R21 (commit 2ffd190, tag r21). No database migration, no new cron line, no new setting, no CSS/JS change,
no view, route or config change.

## What changes
- Attendance Excel (Dashboard Excel button), names as "Employee ID - Name" (e.g. "GV - Gilang"); the name only
  when there is no employee ID:
  - Monthly tab: one column "Employee ID - Name" (the separate Employee ID column is merged into it; the days start
    one column earlier). The CSV of the month has the same columns.
  - Daily tab: the "Name" column is "Employee ID - Name".
  - Leave roster tab, and the Leave roster Excel button: "ID - Name".
- Monthly and Daily tabs: the header lines read in full ("Generated: ...", "Month: ...", "Date: ...") and each total
  shows its whole label over columns A-C with the number in column D (they were cut to "Gene", "Total:").
- Not changed: Reports and Payroll Excel (they already have an Employee ID column; the payroll columns are fixed).

## Files (app root)
`app/Exports/AttendanceDailyExport.php`, `app/Exports/AttendanceMonthExport.php`, `app/Exports/LeaveYearExport.php`,
`app/Services/AttendanceExcelService.php`. No new or deleted files.

## Checks
- Full test suite green (664 tests): Monthly / Daily / roster columns, CSV rows, frozen panes, red UL cells in the
  shifted day columns, header lines and totals layout.
- npm build unchanged (app-WJkap9CG.css, app-BAMQUAeI.js): no public zip.
