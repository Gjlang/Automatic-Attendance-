<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\Category;
use Illuminate\Support\Facades\Validator;

/** CSV (code, category, name, location, asset_number): creates missing categories, creates or updates assets by code. */
class AssetImportService
{
    public const COLUMNS = ['code', 'category', 'name', 'location', 'asset_number'];

    /** @return array{created:int, updated:int, errors:array<string,string>} */
    public function import(string $path): array
    {
        $result = ['created' => 0, 'updated' => 0, 'errors' => []];
        $fh = fopen($path, 'r');
        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), fgetcsv($fh) ?: []);

        if (array_diff(['code', 'category', 'name'], $header)) {
            fclose($fh);
            $result['errors']['Header'] = 'The first row must name the columns: '.implode(', ', self::COLUMNS).'.';

            return $result;
        }

        $line = 1;
        while (($cells = fgetcsv($fh)) !== false) {
            $line++;
            if ($cells === [null]) {
                continue; // blank line
            }
            $cells = array_pad(array_slice($cells, 0, count($header)), count($header), null);
            // Only columns the file has are written, so a file without "location" keeps existing locations.
            $row = array_intersect_key(array_combine($header, $cells), array_flip(self::COLUMNS));
            $row = array_map(fn ($v) => trim((string) $v) === '' ? null : trim((string) $v), $row);

            $validator = Validator::make($row, [
                'code' => ['required', 'string', 'max:20'],
                'category' => ['required', 'string', 'max:100'],
                'name' => ['required', 'string', 'max:255'],
                'location' => ['nullable', 'string', 'max:255'],
                'asset_number' => ['nullable', 'string', 'max:50'],
            ]);
            if ($validator->fails()) {
                $result['errors']["Row {$line}"] = $validator->errors()->first();

                continue;
            }

            $category = Category::firstOrCreate(['name' => $row['category']]);
            $asset = Asset::updateOrCreate(
                ['code' => strtoupper($row['code'])],
                ['category_id' => $category->id] + array_diff_key($row, array_flip(['code', 'category'])),
            );
            $asset->wasRecentlyCreated ? $result['created']++ : $result['updated']++;
        }
        fclose($fh);

        return $result;
    }
}
