<?php

namespace App\Exports;

use App\Services\Logs\LogRegistry;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** "Export all logs": one sheet per log type the requester may export, plus an Info sheet. */
class LogsWorkbook implements WithMultipleSheets
{
    public function __construct(private array $types, private array $filters, private array $info) {}

    public function sheets(): array
    {
        return array_merge(
            [new InfoSheet($this->info)],
            array_map(fn ($t) => new LogSheet($t, $this->filters), array_values(array_intersect(LogRegistry::keys(), $this->types)))
        );
    }
}
