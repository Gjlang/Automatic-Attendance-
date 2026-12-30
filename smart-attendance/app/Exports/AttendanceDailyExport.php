<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The "Daily" tab of the month Excel: one day, one row per employee in arrival order (AttendanceDashboardController::
 * exportMonth builds the rows). Same title / Printed / filter lines as the Monthly tab; the Status cell of an absent
 * employee is light red with dark red text ($report['absent'] = row indexes).
 */
class AttendanceDailyExport extends ReportExport implements WithEvents
{
    private const HEADER = '3730A3';
    private const ABSENT = 'FECACA';
    private const ABSENT_TEXT = '991B1B';

    public function registerEvents(): array
    {
        return [AfterSheet::class => fn (AfterSheet $e) => $this->style($e->sheet->getDelegate())];
    }

    private function style(Worksheet $sheet): void
    {
        $r = $this->report;
        $head = count($r['filters']) + 3 + (isset($r['printed']) ? 1 : 0); // title, Printed, Generated, filters (spacer dropped)
        $cols = count($r['columns']);
        $lastCol = Coordinate::stringFromColumnIndex($cols);
        $last = $head + count($r['rows']);
        $statusCol = Coordinate::stringFromColumnIndex($cols);

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A2:A'.($head - 1))->getFont()->setBold(true);
        $sheet->getStyle("A{$head}:{$lastCol}{$head}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::HEADER]],
        ]);
        foreach ($r['absent'] ?? [] as $i) {
            $sheet->getStyle($statusCol.($head + 1 + $i))->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::ABSENT]],
                'font' => ['bold' => true, 'color' => ['rgb' => self::ABSENT_TEXT]],
            ]);
        }
        $sheet->getStyle("A{$head}:{$lastCol}{$last}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('9CA3AF');
        foreach (['A' => 5, 'B' => 30, 'C' => 10, 'D' => 10, 'E' => 12, 'F' => 24] as $c => $w) {
            $sheet->getColumnDimension($c)->setWidth($w);
        }
        // Printed: everything visible on one page width (long names / statuses wrap instead of running off the page).
        $sheet->getStyle("A{$head}:{$lastCol}{$last}")->getAlignment()->setWrapText(true)->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP);
        $totals = count($r['totals']);
        AttendanceMonthExport::readableLabels($sheet, $head - 1, $last + 1, $last + $totals, 'D');
        $sheet->getStyle('A'.($last + 1).':D'.($last + $totals))->getFont()->setBold(true);
        $sheet->freezePane('A'.($head + 1));
        $sheet->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_PORTRAIT)
            ->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head); // header row on every printed page
        self::brand($sheet);
    }
}
