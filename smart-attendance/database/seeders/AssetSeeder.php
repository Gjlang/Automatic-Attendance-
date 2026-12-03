<?php

namespace Database\Seeders;

use App\Services\AssetImportService;
use Illuminate\Database\Seeder;

/** Initial stock (data/assets.csv), loaded through the same importer admins use. Safe to re-run. */
class AssetSeeder extends Seeder
{
    public function run(AssetImportService $importer): void
    {
        $result = $importer->import(__DIR__.'/data/assets.csv');
        $this->command?->info("Assets: {$result['created']} created, {$result['updated']} updated.");
    }
}
