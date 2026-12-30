<?php

namespace App\Exports;

use Closure;
use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\HeaderFooter;
use PhpOffice\PhpSpreadsheet\Worksheet\HeaderFooterDrawing;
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

    public function registerEvents(): array // subclasses with their own styling call brand() themselves
    {
        return [AfterSheet::class => fn (AfterSheet $e) => self::brand($e->sheet->getDelegate())];
    }

    /**
     * R29: the Bluedale logo, small, top left of every PRINTED page (page header: shows in Print / Page Layout view).
     * It moves no cell, so the sheet stays as narrow as before.
     */
    public static function brand(Worksheet $sheet): void
    {
        $logo = (new HeaderFooterDrawing)->setName('Bluedale')->setPath(resource_path('images/bluedale-logo.png'));
        $logo->setHeight(32);
        $sheet->getHeaderFooter()->addImage($logo, HeaderFooter::IMAGE_HEADER_LEFT);
        $sheet->getHeaderFooter()->setOddHeader('&L&G');
        $sheet->getPageMargins()->setTop(0.85)->setHeader(0.25);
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
