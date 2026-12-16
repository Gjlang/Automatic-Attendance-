<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The month Excel: tab "Monthly" (AttendanceMonthExport), tab "Daily" ($report['daily'], AttendanceDailyExport) and
 * tab "Leave roster" (the Daily tab's day: leave, public holiday, unpaid leave; AttendanceLeaveRosterExport).
 */
class AttendanceWorkbook implements WithMultipleSheets
{
    public function __construct(private array $report) {}

    public function sheets(): array
    {
        return [
            new AttendanceMonthExport($this->report + ['sheet_title' => 'Monthly']),
            new AttendanceDailyExport($this->report['daily'] + ['sheet_title' => 'Daily']),
            new AttendanceLeaveRosterExport($this->report['daily']['roster'] + ['sheet_title' => 'Leave roster']),
        ];
    }
}
