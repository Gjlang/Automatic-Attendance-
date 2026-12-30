<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Admin > Leave > Whole year as Excel, in the layout of the paper "LEAVE SUMMARY": No | NAME (+ join date) | JAN..DEC |
 * B/F | AL | ENT BTD | ALT | MCT, rows grouped by company, black borders, the legend and the Monday box below.
 * Every text cell is written as an explicit string, so a name or note starting with "=" is never a formula.
 */
class LeaveYearExport implements FromArray, WithEvents, WithTitle
{
    public const LEGEND = [
        'AL : Annual Leave (applied 7 days in advance)',
        'EL : Emergency Leave (applied less than 7 days)',
        'MC : Medical Leave (supported with Medical Certificate)',
        'ALT : Annual Leave Taken',
        'UL/AL : Unpaid Leave (applied 7 days in advance)',
        'UL/EL : Emergency Leave (applied less than 7 days)',
        'UL/MC : Medical Leave',
        'MCT : Medical Leave Taken',
        'UL : Unpaid leave (no check-in / check-out)',
    ];

    public const MONDAY_NOTE = ['MON : Send email to AG & Mr Chang (Finger Print) :', '- Attendance Summary', '- Daily Attendance', '- User Movement'];

    public function __construct(private array $sheet) {}

    public function array(): array
    {
        return [];
    }

    public function title(): string
    {
        return $this->sheet['sheet_title'] ?? 'Leave '.$this->sheet['year'];
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => fn (AfterSheet $e) => $this->write($e->sheet->getDelegate())];
    }

    /** Header labels, shared with the web / print view. */
    public static function headers(int $year): array
    {
        return array_merge(['No', 'NAME'], \App\Services\LeaveBoardService::MONTHS, [($year - 1).' B/F', $year.' AL', 'ENT BTD', 'ALT', 'MCT']);
    }

    private function write(Worksheet $ws): void
    {
        $s = $this->sheet;
        $headers = self::headers($s['year']);
        $last = count($headers);                       // 19 columns
        $L = fn (int $c) => Coordinate::stringFromColumnIndex($c);
        $text = fn (int $c, int $r, ?string $v) => $ws->setCellValueExplicit($L($c).$r, (string) $v, DataType::TYPE_STRING);
        $num = fn (int $c, int $r, $v) => $v === null ? null : $ws->setCellValueExplicit($L($c).$r, $v, DataType::TYPE_NUMERIC);

        $text(1, 1, 'LEAVE SUMMARY - '.$s['year']);
        $ws->mergeCells('A1:'.$L($last).'1');
        $ws->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setUnderline(true);
        $ws->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $text(3, 2, "*ALL LEAVE applied is subject to Management's approval"); // R31: right of the logo (A:B, rows 1-3)
        $ws->getStyle('C2')->getFont()->setBold(true)->setItalic(true);
        $text($last - 4, 2, 'Updated as at: '.$s['asOf']->format('j F Y'));
        $ws->getStyle($L($last - 4).'2')->getFont()->setBold(true);

        $r = 4;
        foreach ($headers as $i => $h) {
            $text($i + 1, $r, $h);
        }
        $top = $r;
        $n = 0;
        foreach ($s['groups'] as $group => $rows) {
            $r++;
            $text(2, $r, $group);
            $ws->getStyle("B{$r}")->getFont()->setBold(true)->setUnderline(true);
            foreach ($rows as $row) {
                $r++;
                $num(1, $r, ++$n);
                $text(2, $r, $row['user']->label()."\nJoin Date : ".$row['join_date']?->format('d.m.y'));
                foreach (range(1, 12) as $m) {
                    if ($row['cells'][$m]) {
                        $text(2 + $m, $r, implode("\n", $row['cells'][$m]));
                    }
                }
                if (! $row['eligible']) {
                    $text(15, $r, 'NO ENTITLEMENT');
                    $ws->mergeCells($L(15).$r.':'.$L($last).$r);
                    $ws->getStyle($L(15).$r)->getFont()->setBold(true);
                } else {
                    $num(15, $r, $row['carried']);
                    $num(16, $r, $row['entitled']);
                    $num(17, $r, $row['ent_btd']);
                    $num(18, $r, $row['alt']);
                    $num(19, $r, $row['mct']);
                }
            }
        }

        $range = "A{$top}:".$L($last).$r;
        $ws->getStyle($range)->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '000000']]],
            'alignment' => ['vertical' => Alignment::VERTICAL_TOP, 'wrapText' => true],
            'font' => ['size' => 9],
        ]);
        $ws->getStyle("A{$top}:".$L($last).$top)->applyFromArray([
            'font' => ['bold' => true],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $ws->getStyle("A{$top}:A{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $ws->getStyle($L(15).$top.':'.$L($last).$r)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);

        // Notes legend (left) and the Monday note (right), then the acknowledgement box.
        $r += 2;
        $text(2, $r, 'Notes :');
        $ws->getStyle("B{$r}")->getFont()->setBold(true)->setUnderline(true);
        foreach (self::LEGEND as $i => $line) {
            $text(2, $r + 1 + $i, $line);
        }
        foreach (self::MONDAY_NOTE as $i => $line) {
            $text(9, $r + 1 + $i, $line);
        }
        $ws->getStyle('I'.($r + 1))->getFont()->setBold(true);
        $box = $r + 1;
        $lines = ['*Send to AG Every Monday', 'Updated by: '.($s['updatedBy'] ?? ''), 'Updated as at: '.$s['asOf']->format('j F Y'), 'AG Acknowledgement:', ''];
        foreach ($lines as $i => $line) {
            $text(15, $box + $i, $line);
            $ws->mergeCells($L(15).($box + $i).':'.$L($last).($box + $i));
        }
        $ws->getStyle($L(15).$box.':'.$L($last).($box + count($lines) - 1))->getBorders()->getOutline()->setBorderStyle(Border::BORDER_THIN);
        $ws->getStyle($L(15).$box)->getFont()->setBold(true);

        $ws->getColumnDimension('A')->setWidth(4);
        $ws->getColumnDimension('B')->setWidth(28);
        foreach (range(3, 14) as $c) {
            $ws->getColumnDimension($L($c))->setWidth(13);
        }
        foreach (range(15, $last) as $c) {
            $ws->getColumnDimension($L($c))->setWidth(8);
        }
        $ws->freezePane('C'.($top + 1));
        $ws->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)->setFitToHeight(0);
        $ws->getRowDimension(3)->setRowHeight(22);
        ReportExport::logo($ws, 55);
    }
}
