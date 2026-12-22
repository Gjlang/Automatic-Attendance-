# Release R26: leave form back to the paper layout, company logos, readable Daily sheet

On top of R25 (tag r25, commit e65a736). No database change.

1. Leave form (screen, print, emailed PDF) follows the paper form again: company logos next to each company,
   grey "LEAVE FORM" bar, number boxes on the right. ONE approval box "HOD's / Management's Approval" with the
   HOD on the left and Management on the right (signature, name, date each).
2. Attendance Excel, Daily tab: "Check-in" / "Check-out" (was "First check-in"), short status
   "UL (no check-in / out)", text wraps, prints portrait on one page width with the header row on every page.

Files: 3 views, 2 PHP files; public: new CSS build, images/companies/{integrated,media,publishing}.png.
Checks: full test suite green (680). Not checked on the live server.
