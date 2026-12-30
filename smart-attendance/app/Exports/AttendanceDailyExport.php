<?php

namespace App\Exports;

use Generator;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The "Daily" tab of the month Excel: one day, one row per employee in arrival order (AttendanceDashboardController::
 * exportMonth builds the rows). R30 layout (HR's paper sheet): Bluedale logo top left (A:B), title / Generated / filters
 * to its right (column C), a merged "Check" box over IN / OUT, then the table and the totals. The Status cell of an
 * absent employee is light red with dark red text ($report['absent'] = row indexes).
 */
class AttendanceDailyExport extends ReportExport implements WithEvents
{
    private const HEADER = '3730A3';
    private const CHECK = '1F3864';
    private const ABSENT = 'FECACA';
    private const ABSENT_TEXT = '991B1B';
    private const LOGO_ROWS = 5; // rows 1-5 hold the logo; "Check" on row 6, the table header on row 7

    public function generator(): Generator
    {
        $r = $this->report;
        // The date is in the title, so the "Date" filter line is not repeated; other filters (department...) stay.
        $info = [config('app.name').' - '.$r['title'], 'Generated: '.$r['generated_at']];
        foreach ($r['filters'] as $k => $v) {
            if ($k !== 'Date') {
                $info[] = $k.': '.self::cell($v);
            }
        }
        foreach (array_pad($info, max(self::LOGO_ROWS, count($info)), ' ') as $line) {
            yield [' ', ' ', $line]; // a blank row would be dropped and move the table up
        }
        yield [' ', ' ', 'Check'];
        yield $r['columns'];
        foreach ($r['rows'] as $row) {
            $this->rows++;
            yield array_map([self::class, 'cell'], array_values($row));
        }
        foreach ($r['totals'] as $k => $v) {
            yield ['Total: '.$k, $v];
        }
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => fn (AfterSheet $e) => $this->style($e->sheet->getDelegate())];
    }

    private function style(Worksheet $sheet): void
    {
        $r = $this->report;
        $infoRows = max(self::LOGO_ROWS, 2 + count(array_diff_key($r['filters'], ['Date' => 1])));
        $check = $infoRows + 1;
        $head = $check + 1;
        $cols = count($r['columns']);
        $lastCol = Coordinate::stringFromColumnIndex($cols);
        $last = $head + count($r['rows']);

        // Clear the placeholder spaces of the top block.
        for ($row = 1; $row <= $check; $row++) {
            foreach (['A', 'B'] as $c) {
                $sheet->setCellValue("{$c}{$row}", null);
            }
            if (trim((string) $sheet->getCell("C{$row}")->getValue()) === '') {
                $sheet->setCellValue("C{$row}", null);
            }
        }
        $sheet->getStyle('C1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle("C2:C{$infoRows}")->getFont()->setBold(true);

        $logo = new Drawing;
        $logo->setName('Bluedale')->setPath(resource_path('images/bluedale-logo.png'))->setCoordinates('A2');
        $logo->setWidth(230)->setOffsetX(6)->setOffsetY(4);
        $logo->setWorksheet($sheet);

        $sheet->mergeCells("C{$check}:D{$check}");
        $sheet->getStyle("C{$check}:D{$check}")->applyFromArray([
            'font' => ['color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::CHECK]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet->getStyle("A{$head}:{$lastCol}{$head}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::HEADER]],
        ]);
        $sheet->getStyle("C{$head}:D{$head}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        foreach ($r['absent'] ?? [] as $i) {
            $sheet->getStyle($lastCol.($head + 1 + $i))->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::ABSENT]],
                'font' => ['bold' => true, 'color' => ['rgb' => self::ABSENT_TEXT]],
            ]);
        }
        $sheet->getStyle("A{$head}:{$lastCol}{$last}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('9CA3AF');
        foreach (['A' => 5, 'B' => 30, 'C' => 8, 'D' => 8, 'E' => 7, 'F' => 16] as $c => $w) {
            $sheet->getColumnDimension($c)->setWidth($w);
        }
        // Printed: everything visible on one page width (long names / statuses wrap instead of running off the page).
        $sheet->getStyle("A{$head}:{$lastCol}{$last}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $totals = count($r['totals']);
        AttendanceMonthExport::readableLabels($sheet, 1, $last + 1, $last + $totals, 'D'); // totals: label A:C, number in D
        $sheet->getStyle('A'.($last + 1).':D'.($last + $totals))->getFont()->setBold(true);
        $sheet->freezePane('A'.($head + 1));
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($check, $head); // "Check" + header on every printed page
    }
}
