<?php

namespace App\Console\Commands;

use App\Services\Darbai6ProductCodeImporter;
use Illuminate\Console\Command;

class ImportDarbai6ProductCodes extends Command
{
    protected $signature = 'products:import-darbai6-codes
                            {path? : Path to database/data/darbai6-product-codes.json}';

    protected $description = 'Apply Darbai_6 F Duomenys product codes (alternative_code / dsv_code) onto matching products';

    public function handle(Darbai6ProductCodeImporter $importer): int
    {
        $path = $this->argument('path')
            ?: database_path('data/darbai6-product-codes.json');

        if (! is_file($path)) {
            $this->error('File not found: '.$path);

            return self::FAILURE;
        }

        $this->info('Importing from '.$path);

        $result = $importer->import($path);

        $this->info('Updated products: '.$result['updated']);
        $this->info('Skipped (already matched): '.$result['skipped']);

        if ($result['missing'] !== []) {
            $this->warn('Missing product_code ('.count($result['missing']).'):');
            foreach (array_slice($result['missing'], 0, 30) as $code) {
                $this->line('  - '.$code);
            }
        }

        return self::SUCCESS;
    }
}
