<?php

namespace App\Exports;

use App\Services\PayrollService;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

/** Header row on line 1, one row per employee, nothing else: safe to import as-is. */
class PayrollExport extends DefaultValueBinder implements FromArray, WithCustomValueBinder, WithTitle
{
    /** Kept as text in Excel so IDs like 00123 keep their zeros. */
    private const TEXT = ['period_start', 'period_end', 'employee_id', 'name', 'department', 'leave_days_by_type', 'locked', 'locked_at'];

    public function __construct(private array $rows) {}

    public function array(): array
    {
        return [PayrollService::COLUMNS, ...self::lines($this->rows)];
    }

    /** @return list<list<mixed>> rows in COLUMNS order, formula-safe */
    public static function lines(array $rows): array
    {
        return array_map(fn ($row) => array_map(fn ($c) => self::cell($row[$c] ?? ''), PayrollService::COLUMNS), $rows);
    }

    /** CSV written directly so values stay exactly as documented (e.g. 7.50, 00123). */
    public static function csv(array $rows, $stream): void
    {
        fputcsv($stream, PayrollService::COLUMNS, escape: '');
        foreach (self::lines($rows) as $line) {
            fputcsv($stream, $line, escape: '');
        }
    }

    public function bindValue(Cell $cell, $value): bool
    {
        $column = PayrollService::COLUMNS[Coordinate::columnIndexFromString($cell->getColumn()) - 1] ?? null;
        if ($cell->getRow() > 1 && in_array($column, self::TEXT, true)) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    /** Spreadsheet formula injection: text starting with = + - @ tab or CR is prefixed with an apostrophe. */
    public static function cell(mixed $value): mixed
    {
        return is_string($value) && $value !== '' && ! is_numeric($value) && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)
            ? "'".$value : $value;
    }

    public function title(): string
    {
        return 'Payroll';
    }
}
