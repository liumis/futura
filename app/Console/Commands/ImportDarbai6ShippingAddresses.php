<?php

namespace App\Console\Commands;

use App\Services\Darbai6ShippingAddressImporter;
use Illuminate\Console\Command;

class ImportDarbai6ShippingAddresses extends Command
{
    protected $signature = 'customers:import-darbai6-shipping-addresses
                            {path? : Path to Darbai_6.html or database/data/darbai6-adresai.json}';

    protected $description = 'Import shipping addresses from Darbai_6 Adresai onto matching customer users';

    public function handle(Darbai6ShippingAddressImporter $importer): int
    {
        $path = $this->argument('path')
            ?: database_path('data/darbai6-adresai.json');

        if (! is_file($path)) {
            $fallback = ($_SERVER['USERPROFILE'] ?? $_SERVER['HOME'] ?? '')
                .DIRECTORY_SEPARATOR.'Downloads'
                .DIRECTORY_SEPARATOR.'Darbai_6.html';
            $path = is_file($fallback) ? $fallback : $path;
        }

        if (! is_file($path)) {
            $this->error('File not found: '.$path);

            return self::FAILURE;
        }

        $this->info('Importing from '.$path);

        $result = $importer->import($path);

        $this->info('Matched address-book rows: '.$result['matched']);
        $this->info('Addresses created: '.$result['addresses_created']);
        $this->info('Skipped (duplicate address): '.$result['addresses_skipped']);

        if ($result['unmatched'] !== []) {
            $this->warn('Unmatched companies ('.count($result['unmatched']).'):');
            foreach ($result['unmatched'] as $name) {
                $this->line('  - '.$name);
            }
        }

        return self::SUCCESS;
    }
}
