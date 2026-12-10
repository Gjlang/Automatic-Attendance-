<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** The month Excel: tab "Monthly" (AttendanceMonthExport) and tab "Daily" ($report['daily'], AttendanceDailyExport). */
class AttendanceWorkbook implements WithMultipleSheets
{
    public function __construct(private array $report) {}

    public function sheets(): array
    {
        return [
            new AttendanceMonthExport($this->report + ['sheet_title' => 'Monthly']),
            new AttendanceDailyExport($this->report['daily'] + ['sheet_title' => 'Daily']),
        ];
    }
}
