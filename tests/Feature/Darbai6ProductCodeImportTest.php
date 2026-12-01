<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\Darbai6ProductCodeImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Darbai6ProductCodeImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_sets_alternative_and_dsv_codes(): void
    {
        $paloma = Product::factory()->create([
            'product_code' => 'PA101-30',
            'alternative_code' => null,
            'dsv_code' => null,
        ]);
        $catalog = Product::factory()->create([
            'product_code' => '/AGNONA/KATALOGAI',
            'alternative_code' => '/AGNONA/KATALOGAI',
            'dsv_code' => null,
        ]);

        $path = storage_path('framework/testing/darbai6-product-codes-sample.json');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, json_encode([
            'products' => [
                [
                    'product_code' => 'PA101-30',
                    'alternative_code' => 'PALOMA101WHITE30',
                    'dsv_code' => '25229E101WHITE30',
                ],
                [
                    'product_code' => '/AGNONA/KATALOGAI',
                    'alternative_code' => '/AGNONA/KATALOGAI',
                    'dsv_code' => '/AGNONA/CATALOGUES',
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $result = app(Darbai6ProductCodeImporter::class)->import($path);

        $this->assertSame(2, $result['updated']);
        $this->assertSame([], $result['missing']);

        $paloma->refresh();
        $catalog->refresh();

        $this->assertSame('PALOMA101WHITE30', $paloma->alternative_code);
        $this->assertSame('25229E101WHITE30', $paloma->dsv_code);
        $this->assertSame('/AGNONA/CATALOGUES', $catalog->dsv_code);

        $again = app(Darbai6ProductCodeImporter::class)->import($path);
        $this->assertSame(0, $again['updated']);
        $this->assertSame(2, $again['skipped']);
    }

    public function test_import_preserves_supplier_alt_as_dsv_when_setting_futura_alt(): void
    {
        $product = Product::factory()->create([
            'product_code' => 'PA103-30',
            'alternative_code' => '25229E103PEARL30',
            'dsv_code' => null,
        ]);

        $result = app(Darbai6ProductCodeImporter::class)->importRows([
            [
                'product_code' => 'PA103-30',
                'alternative_code' => 'PALOMA103PEARL30',
                'dsv_code' => null,
            ],
        ]);

        $this->assertSame(1, $result['updated']);
        $product->refresh();
        $this->assertSame('PALOMA103PEARL30', $product->alternative_code);
        $this->assertSame('25229E103PEARL30', $product->dsv_code);
    }
}
