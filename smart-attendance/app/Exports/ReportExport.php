<?php

namespace App\Exports;

use Closure;
use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * A report as one sheet: title, filters, generation time, table, totals.
 * Works with ReportService::run() (rows Collection, totals array) and ::stream() (rows generator, totals closure);
 * the same lines feed the CSV writer in ExportService. $rows counts the data rows written.
 */
class ReportExport implements FromGenerator, WithEvents, WithTitle
{
    public int $rows = 0;

    public function __construct(protected array $report) {} // protected: AttendanceMonthExport styles the same report

    public function generator(): Generator
    {
        $r = $this->report;
        yield [config('app.name').' - '.$r['title']];
        if (isset($r['printed'])) {
            yield ['Printed: '.$r['printed']];
        }
        yield ['Generated', $r['generated_at']];
        foreach ($r['filters'] as $k => $v) {
            yield [$k, self::cell($v)];
        }
        yield [];
        yield $r['columns'];
        foreach ($r['rows'] as $row) {
            $this->rows++;
            yield array_map([self::class, 'cell'], array_values($row));
        }
        yield [];
        $totals = $r['totals'] instanceof Closure ? ($r['totals'])() : $r['totals'];
        foreach ($totals as $k => $v) {
            yield ['Total: '.$k, $v];
        }
    }

    public function registerEvents(): array // subclasses with their own layout place the logo themselves
    {
        return [AfterSheet::class => function (AfterSheet $e) {
            if (empty($this->report['plain'])) { // 'plain': a CSV written through this class stays plain
                self::brand($e->sheet->getDelegate());
            }
        }];
    }

    /**
     * R31: a plain report sheet gets 4 empty rows on top with the Bluedale logo in them (top left, as the Daily tab).
     * shortcut: inserting rows rewrites every cell once; fine for report sizes, CSV is the format for huge ranges.
     */
    public static function brand(Worksheet $sheet): void
    {
        $sheet->insertNewRowBefore(1, 4);
        self::logo($sheet, 60);
    }

    /** R30/R31: the Bluedale logo inside the sheet, top left at A1, $height px high (keeps its proportions). */
    public static function logo(Worksheet $sheet, int $height): void
    {
        $d = new Drawing;
        $d->setName('Bluedale')->setPath(resource_path('images/bluedale-logo.png'))->setCoordinates('A1');
        $d->setHeight($height)->setOffsetX(6)->setOffsetY(4);
        $d->setWorksheet($sheet);
    }

    /** Moves the text of A$from..A$to to column $col with its style, so columns A:B are free for the logo. */
    public static function moveInfo(Worksheet $sheet, int $from, int $to, string $col): void
    {
        for ($r = $from; $r <= $to; $r++) {
            $sheet->setCellValue("{$col}{$r}", $sheet->getCell("A{$r}")->getValue());
            $sheet->duplicateStyle($sheet->getStyle("A{$r}"), "{$col}{$r}");
            $sheet->setCellValue("A{$r}", null);
        }
    }

    /** Text that a spreadsheet would run as a formula (=, +, -, @, tab, CR) is prefixed with an apostrophe. */
    public static function cell(mixed $value): mixed
    {
        return is_string($value) && preg_match('/^[=+\-@\t\r]/', $value) && ! is_numeric($value) ? "'".$value : $value;
    }

    public function title(): string
    {
        return substr($this->report['sheet_title'] ?? $this->report['title'], 0, 31);
    }
}
