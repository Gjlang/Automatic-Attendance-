<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithTitle;

/** First sheet: what this file is, filters used, who made it and when. */
class InfoSheet implements FromArray, WithTitle
{
    public function __construct(private array $lines) {}

    public function array(): array
    {
        return array_map(fn ($k, $v) => [$k, is_array($v) ? json_encode($v) : $v], array_keys($this->lines), $this->lines);
    }

    public function title(): string
    {
        return 'Info';
    }
}
