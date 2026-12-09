<?php

namespace App\Console\Commands;

use App\Services\ProductWeightExcelImporter;
use Illuminate\Console\Command;

class ImportProductWeights extends Command
{
    protected $signature = 'products:import-weights {path? : Path to Svoriai.xlsx}';

    protected $description = 'Import product weights (SVORIS / TŪTA / DĖŽĖ / MAIŠAS) from Excel by product code';

    public function handle(ProductWeightExcelImporter $importer): int
    {
        $path = $this->argument('path')
            ?: database_path('data/svoriai-weights.xlsx');

        if (! is_file($path)) {
            $this->error('File not found: '.$path);

            return self::FAILURE;
        }

        $stats = $importer->import($path);

        $this->info('Rows: '.$stats['rows']);
        $this->info('Updated: '.$stats['updated']);
        $this->info('Unchanged: '.$stats['unchanged']);
        $this->info('Missing: '.count($stats['missing']));

        if ($stats['missing'] !== []) {
            foreach (array_slice($stats['missing'], 0, 40) as $code) {
                $this->line('  - '.$code);
            }
            if (count($stats['missing']) > 40) {
                $this->line('  … +'.(count($stats['missing']) - 40).' more');
            }
        }

        return self::SUCCESS;
    }
}
