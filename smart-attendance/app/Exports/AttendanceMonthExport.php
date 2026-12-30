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
 * The month grid (AttendanceDashboardController::exportMonth) as a formatted table: two header rows (the day merged
 * above its In / Out), coloured header, borders,
 * each day's In / Out as a shaded pair, grey weekends, coloured L / H, red absent days, frozen names + header, filter arrows.
 * Same rows as ReportExport (CSV ignores the styling). Columns: No., Employee, ID, Department, (day In, day Out)..., 4 summary.
 */
class AttendanceMonthExport extends ReportExport implements WithEvents
{
    private const HEADER = '3730A3';   // indigo
    private const PAIR = 'EEF2FF';     // light indigo band on every other day
    private const WEEKEND = 'E5E7EB';  // grey
    private const LEAVE = 'BAE6FD';    // sky
    private const HOLIDAY = 'DDD6FE';  // violet
    private const SUMMARY = 'FEF3C7';  // amber
    private const ABSENT = 'FECACA';   // light red fill ...
    private const ABSENT_TEXT = '991B1B'; // ... dark red text
    private const SUMMARY_COLS = 4;
    private const FIRST_DAY = 4;          // column D: No., Employee ID - Name, Department come first

    public function registerEvents(): array
    {
        return [AfterSheet::class => fn (AfterSheet $e) => $this->style($e->sheet->getDelegate())];
    }

    /**
     * Column A is the narrow "No." column, so labels written there were cut off by the value in B ("Gene", "Total:").
     * Header rows 2..$lastInfo with a value in B become "Label: value" in A (reads across the empty cells); each totals row gets its
     * label over A..(column before $valueCol) and its number in $valueCol.
     */
    public static function readableLabels(Worksheet $sheet, int $lastInfo, int $totalsStart, int $totalsEnd, string $valueCol): void
    {
        for ($row = 2; $row <= $lastInfo; $row++) {
            $label = (string) $sheet->getCell("A{$row}")->getValue();
            if ($label !== '' && (string) $sheet->getCell("B{$row}")->getValue() !== '') { // "Printed: ..." has no B
                $sheet->setCellValueExplicit("A{$row}", $label.': '.$sheet->getCell("B{$row}")->getFormattedValue(), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->setCellValue("B{$row}", null);
            }
        }
        $before = Coordinate::stringFromColumnIndex(Coordinate::columnIndexFromString($valueCol) - 1);
        for ($row = $totalsStart; $row <= $totalsEnd; $row++) {
            $value = $sheet->getCell("B{$row}")->getValue();
            $sheet->setCellValue("B{$row}", null);
            $sheet->setCellValue("{$valueCol}{$row}", $value);
            $sheet->mergeCells("A{$row}:{$before}{$row}");
            $sheet->getStyle("{$valueCol}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        }
    }

    private function style(Worksheet $sheet): void
    {
        $r = $this->report;
        // title, Printed, Generated, filters, then the header (empty spacer rows are dropped on write)
        $top = count($r['filters']) + 3 + (isset($r['printed']) ? 1 : 0);
        $sheet->insertNewRowBefore($top, 1);              // second header row: day on top, In / Out below
        $head = $top + 1;
        $last = $head + count($r['rows']);
        $cols = count($r['columns']);
        $lastCol = Coordinate::stringFromColumnIndex($cols);
        $firstSummary = $cols - self::SUMMARY_COLS + 1;
        $col = fn (int $i) => Coordinate::stringFromColumnIndex($i);
        $fill = fn (string $range, string $rgb) => $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($rgb);

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A2:A'.($top - 1))->getFont()->setBold(true);

        // Two header rows: No. / Employee / ID / Department and the summary span both; each day spans its In + Out.
        for ($c = 1; $c <= $cols; $c++) {
            if ($c >= self::FIRST_DAY && $c < $firstSummary) {
                continue;
            }
            $sheet->setCellValue($col($c).$top, $r['columns'][$c - 1]);
            $sheet->setCellValue($col($c).$head, null);
            $sheet->mergeCells($col($c).$top.':'.$col($c).$head);
        }
        for ($c = self::FIRST_DAY; $c < $firstSummary; $c += 2) {
            $sheet->setCellValue($col($c).$top, trim(substr((string) $r['columns'][$c - 1], 0, -3))); // "01 Tue In" -> "01 Tue"
            $sheet->mergeCells($col($c).$top.':'.$col($c + 1).$top);
            $sheet->setCellValue($col($c).$head, 'In');
            $sheet->setCellValue($col($c + 1).$head, 'Out');
        }
        $sheet->getStyle("A{$top}:{$lastCol}{$head}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $fill("A{$top}:{$lastCol}{$head}", self::HEADER);

        // Day columns: alternate bands per day, grey weekends, L / H cells coloured.
        for ($c = self::FIRST_DAY; $c < $firstSummary; $c += 2) {
            $pair = $col($c).($head + 1).':'.$col($c + 1).$last;
            $label = (string) $r['columns'][$c - 1];
            if (str_contains($label, ' Sat ') || str_contains($label, ' Sun ')) {
                $fill($pair, self::WEEKEND);
                $fill($col($c).$top.':'.$col($c + 1).$head, '6B7280');
            } elseif ((($c - self::FIRST_DAY) / 2) % 2 === 1) {
                $fill($pair, self::PAIR);
            }
            $sheet->getStyle($col($c).$top.':'.$col($c + 1).$last)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle($col($c).$top.':'.$col($c).$last)->getBorders()->getLeft()->setBorderStyle(Border::BORDER_MEDIUM);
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

        // Absent days: that employee's In + Out cells of that day only.
        foreach ($r['absent'] ?? [] as $i => $days) {
            foreach ($days as $k) {
                $c = self::FIRST_DAY + 2 * $k;
                $sheet->getStyle($col($c).($head + 1 + $i).':'.$col($c + 1).($head + 1 + $i))->applyFromArray([
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::ABSENT]],
                    'font' => ['bold' => true, 'color' => ['rgb' => self::ABSENT_TEXT]],
                ]);
            }
        }

        // Summary on the right: amber, bold, centred.
        $summary = $col($firstSummary).($head + 1).':'.$lastCol.$last;
        $fill($summary, self::SUMMARY);
        $sheet->getStyle($summary)->getFont()->setBold(true);
        $sheet->getStyle($col($firstSummary).$top.':'.$lastCol.$last)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle($col($firstSummary).$top.':'.$col($firstSummary).$last)->getBorders()->getLeft()->setBorderStyle(Border::BORDER_MEDIUM);
        for ($c = $firstSummary; $c <= $cols; $c++) {
            $sheet->getColumnDimension($col($c))->setWidth(9);
        }

        // Thin grid on the whole table, names readable, names + header stay visible, filter arrows.
        $sheet->getStyle("A{$top}:{$lastCol}{$last}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('9CA3AF');
        $sheet->getColumnDimension('A')->setWidth(5);
        $sheet->getColumnDimension('B')->setWidth(30);
        $sheet->getColumnDimension('C')->setWidth(15);
        $sheet->freezePane('D'.($head + 1));
        $sheet->setAutoFilter("A{$head}:{$lastCol}{$last}");

        // Totals bold, then a legend under them.
        $totalsStart = $last + 1;
        $totalsEnd = $totalsStart + count($r['totals']) - 1;
        self::readableLabels($sheet, $top - 1, $totalsStart, $totalsEnd, 'D');
        self::moveInfo($sheet, 1, $top - 1, 'C'); // R31: title / Printed / Generated / Month right of the logo (A:B)
        self::logo($sheet, 63);
        $sheet->getStyle("A{$totalsStart}:D{$totalsEnd}")->getFont()->setBold(true);
        $legend = $totalsEnd + 2;
        $sheet->setCellValue("A{$legend}", 'Legend: L = leave (blue), H = public holiday (violet), red UL = unpaid leave (no check-in / check-out): a working day '
            .'whose working hours are over, with no check-in or no check-out, and no approved leave, authorised absence or correction. "Not yet" = today, no check-in so far. Grey columns = weekend. '
            .'Present / Late = days as in Reports > Monthly attendance; Unpaid (UL) / Leave = the days marked in the grid.');
        $sheet->getStyle("A{$legend}")->getFont()->setItalic(true)->getColor()->setRGB('4B5563');
        // Merged over the whole table and wrapped, so the printed page shows all of it (it ran off the page).
        $sheet->mergeCells("A{$legend}:{$lastCol}{$legend}");
        $sheet->getStyle("A{$legend}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $sheet->getRowDimension($legend)->setRowHeight(48);

        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($top, $head);
    }
}
