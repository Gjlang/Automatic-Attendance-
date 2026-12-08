<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithTitle;

/** A report as one sheet: title, filters, generation time, table, totals. */
class ReportExport implements FromArray, WithTitle
{
    public function __construct(protected array $report) {}

    public function array(): array
    {
        $r = $this->report;
        $out = [[config('app.name').' - '.$r['title']], ['Generated', $r['generated_at']]];
        foreach ($r['filters'] as $k => $v) {
            $out[] = [$k, $v];
        }
        $out[] = [];
        $out[] = $r['columns'];
        foreach ($r['rows'] as $row) {
            $out[] = array_values($row);
        }
        $out[] = [];
        foreach ($r['totals'] as $k => $v) {
            $out[] = ['Total: '.$k, $v];
        }

        return $out;
    }

    public function title(): string
    {
        return substr($this->report['title'], 0, 31);
    }
}
