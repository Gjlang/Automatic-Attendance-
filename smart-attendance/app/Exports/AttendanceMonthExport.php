<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The month grid (AttendanceDashboardController::exportMonth) as a formatted table: coloured header, borders,
 * each day's In / Out as a shaded pair, grey weekends, coloured L / H, frozen names + header, filter arrows.
 * Same rows as ReportExport (CSV ignores the styling). Columns: Employee, ID, Department, (day In, day Out)..., 4 summary.
 */
class AttendanceMonthExport extends ReportExport implements WithEvents
{
    private const HEADER = '3730A3';   // indigo
    private const PAIR = 'EEF2FF';     // light indigo band on every other day
    private const WEEKEND = 'E5E7EB';  // grey
    private const LEAVE = 'BAE6FD';    // sky
    private const HOLIDAY = 'DDD6FE';  // violet
    private const SUMMARY = 'FEF3C7';  // amber
    private const SUMMARY_COLS = 4;

    public function registerEvents(): array
    {
        return [AfterSheet::class => fn (AfterSheet $e) => $this->style($e->sheet->getDelegate())];
    }

    private function style(Worksheet $sheet): void
    {
        $r = $this->report;
        $head = count($r['filters']) + 3;                 // title, Generated, filters, then the header (empty spacer rows are dropped on write)
        $last = $head + count($r['rows']);
        $cols = count($r['columns']);
        $lastCol = Coordinate::stringFromColumnIndex($cols);
        $firstSummary = $cols - self::SUMMARY_COLS + 1;
        $col = fn (int $i) => Coordinate::stringFromColumnIndex($i);
        $fill = fn (string $range, string $rgb) => $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($rgb);

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A2:A'.($head - 1))->getFont()->setBold(true);

        // Header: white on indigo, wrapped so "01 Tue In" is never cut off.
        $sheet->getStyle("A{$head}:{$lastCol}{$head}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $fill("A{$head}:{$lastCol}{$head}", self::HEADER);
        $sheet->getRowDimension($head)->setRowHeight(30);

        // Day columns: alternate bands per day, grey weekends, L / H cells coloured.
        for ($c = 4; $c < $firstSummary; $c += 2) {
            $pair = $col($c).($head + 1).':'.$col($c + 1).$last;
            $label = (string) $r['columns'][$c - 1];
            if (str_contains($label, ' Sat ') || str_contains($label, ' Sun ')) {
                $fill($pair, self::WEEKEND);
                $fill($col($c).$head.':'.$col($c + 1).$head, '6B7280');
            } elseif ((($c - 4) / 2) % 2 === 1) {
                $fill($pair, self::PAIR);
            }
            $sheet->getStyle($col($c).($head).':'.$col($c + 1).$last)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle($col($c).($head).':'.$col($c).$last)->getBorders()->getLeft()->setBorderStyle(Border::BORDER_MEDIUM);
            $sheet->getColumnDimension($col($c))->setWidth(7.5);
            $sheet->getColumnDimension($col($c + 1))->setWidth(7.5);
        }
        foreach (array_values($r['rows']->all()) as $i => $row) {
            foreach (array_values($row) as $j => $value) {
                if ($value === 'L' || $value === 'H') {
                    $cell = $col($j + 1).($head + 1 + $i);
                    $fill($cell, $value === 'L' ? self::LEAVE : self::HOLIDAY);
                    $sheet->getStyle($cell)->getFont()->setBold(true);
                }
            }
        }

        // Summary on the right: amber, bold, centred.
        $summary = $col($firstSummary).($head + 1).':'.$lastCol.$last;
        $fill($summary, self::SUMMARY);
        $sheet->getStyle($summary)->getFont()->setBold(true);
        $sheet->getStyle($col($firstSummary).$head.':'.$lastCol.$last)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle($col($firstSummary).$head.':'.$col($firstSummary).$last)->getBorders()->getLeft()->setBorderStyle(Border::BORDER_MEDIUM);
        for ($c = $firstSummary; $c <= $cols; $c++) {
            $sheet->getColumnDimension($col($c))->setWidth(9);
        }

        // Thin grid on the whole table, names readable, names + header stay visible, filter arrows.
        $sheet->getStyle("A{$head}:{$lastCol}{$last}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('9CA3AF');
        $sheet->getColumnDimension('A')->setWidth(24);
        $sheet->getColumnDimension('B')->setWidth(11);
        $sheet->getColumnDimension('C')->setWidth(15);
        $sheet->freezePane('D'.($head + 1));
        $sheet->setAutoFilter("A{$head}:{$lastCol}{$last}");

        // Totals bold, then a legend under them.
        $totalsStart = $last + 1;
        $totalsEnd = $totalsStart + count($r['totals']) - 1;
        $sheet->getStyle("A{$totalsStart}:B{$totalsEnd}")->getFont()->setBold(true);
        $legend = $totalsEnd + 2;
        $sheet->setCellValue("A{$legend}", 'Legend: L = leave (blue), H = public holiday (violet), grey columns = weekend. '
            .'Present / Late / Absent / Leave = days, counted as in Reports > Monthly attendance.');
        $sheet->getStyle("A{$legend}")->getFont()->setItalic(true)->getColor()->setRGB('4B5563');

        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($head, $head);
    }
}
