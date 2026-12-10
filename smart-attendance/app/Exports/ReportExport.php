<?php

namespace App\Exports;

use Closure;
use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * A report as one sheet: title, filters, generation time, table, totals.
 * Works with ReportService::run() (rows Collection, totals array) and ::stream() (rows generator, totals closure);
 * the same lines feed the CSV writer in ExportService. $rows counts the data rows written.
 */
class ReportExport implements FromGenerator, WithTitle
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
