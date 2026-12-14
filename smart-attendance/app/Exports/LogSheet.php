<?php

namespace App\Exports;

use App\Services\Logs\LogRegistry;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

/** One log type as a sheet. FromQuery reads in chunks (config excel.exports.chunk_size), so memory stays flat. */
class LogSheet implements FromQuery, WithHeadings, WithMapping, WithTitle
{
    public function __construct(private string $type, private array $filters) {}

    public function query(): Builder
    {
        return LogRegistry::query($this->type, $this->filters);
    }

    public function headings(): array
    {
        return LogRegistry::get($this->type)['columns'];
    }

    public function map($row): array
    {
        // Log text comes from users (reasons, e-mails tried, browser names): never let a spreadsheet run it as a formula.
        return array_map([ReportExport::class, 'cell'], LogRegistry::row($this->type, $row));
    }

    public function title(): string
    {
        return substr(LogRegistry::get($this->type)['label'], 0, 31);
    }
}
