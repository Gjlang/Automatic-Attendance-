<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The "Leave roster" tab of the month Excel (AttendanceExcelService::roster): one day, who is on leave / public
 * holiday / unpaid leave (no check-in) / not yet in. Same title, bold "Printed:" row, header colour and code colours
 * as the Monthly tab (L blue, H violet, red UL), with the legend under the totals.
 */
class AttendanceLeaveRosterExport extends ReportExport implements WithEvents
{
    private const HEADER = '3730A3';
    private const COLOURS = ['L' => ['BAE6FD', '111827'], 'H' => ['DDD6FE', '111827'], 'UL' => ['FECACA', '991B1B']];

    public function registerEvents(): array
    {
        return [AfterSheet::class => fn (AfterSheet $e) => $this->style($e->sheet->getDelegate())];
    }

    private function style(Worksheet $sheet): void
    {
        $r = $this->report;
        $head = count($r['filters']) + 4; // title, Printed, Generated, filters (spacer dropped), then the header
        $rows = array_values($r['rows']->all());
        $last = $head + count($rows);

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A2:A'.($head - 1))->getFont()->setBold(true);
        $sheet->getStyle("A{$head}:H{$head}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::HEADER]],
        ]);
        foreach ($rows as $i => $row) {
            $colour = self::COLOURS[$row[2]] ?? null;
            if ($colour) {
                [$fill, $text] = $colour;
                $sheet->getStyle('C'.($head + 1 + $i))->applyFromArray([
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $fill]],
                    'font' => ['bold' => true, 'color' => ['rgb' => $text]],
                ]);
            }
        }
        $sheet->getStyle("A{$head}:H{$last}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('9CA3AF');
        foreach (['A' => 5, 'B' => 28, 'C' => 8, 'D' => 34, 'E' => 24, 'F' => 13, 'G' => 13, 'H' => 13] as $c => $w) {
            $sheet->getColumnDimension($c)->setWidth($w);
        }
        $totalsEnd = $last + count($r['totals']); // empty spacer rows are dropped on write: totals follow the table
        $sheet->getStyle('A'.($last + 1).":B{$totalsEnd}")->getFont()->setBold(true);
        $legend = $totalsEnd + 2;
        $sheet->setCellValue("A{$legend}", 'Legend: L = leave (blue), H = public holiday (violet), red UL = unpaid leave (no check-in): a working day '
            .'that is over, with no check-in and no approved leave, authorised absence or correction. "Not yet" = today, no check-in so far '
            .'(decided after the day). Working days = weekends and public holidays not counted.');
        $sheet->getStyle("A{$legend}")->getFont()->setItalic(true)->getColor()->setRGB('4B5563');
        $sheet->freezePane('A'.($head + 1));
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
    }
}
