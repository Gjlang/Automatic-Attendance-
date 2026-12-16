<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * The month Excel, in this order: tab "Daily" ($report['daily'], AttendanceDailyExport), tab "Monthly" (AttendanceMonthExport) and
 * tab "Leave roster" ($report['roster']: the whole year in the paper LEAVE SUMMARY layout, LeaveYearExport).
 */
class AttendanceWorkbook implements WithMultipleSheets
{
    public function __construct(private array $report) {}

    public function sheets(): array
    {
        return [
            new AttendanceDailyExport($this->report['daily'] + ['sheet_title' => 'Daily']),
            new AttendanceMonthExport($this->report + ['sheet_title' => 'Monthly']),
            new LeaveYearExport($this->report['roster'] + ['sheet_title' => 'Leave roster']),
        ];
    }
}
