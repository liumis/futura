<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\ProductWeightExcelImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ProductWeightExcelImporterTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_weights_by_alternative_and_dsv_code(): void
    {
        $byAlt = Product::factory()->create([
            'product_code' => 'CH102-30',
            'alternative_code' => 'CHANCE102ALLURING30',
            'dsv_code' => null,
        ]);
        $byDsv = Product::factory()->create([
            'product_code' => 'ER2115-30',
            'alternative_code' => null,
            'dsv_code' => 'DO/ERAS/BI-ELAST2115',
        ]);
        Product::factory()->create([
            'product_code' => 'OTHER-20',
            'alternative_code' => 'OTHER20',
        ]);

        $path = $this->writeWorkbook([
            ['KODAS', 'PAVADINIMAS', 'VNT', 'SVORIS', 'TŪTA', 'DĖŽĖ', 'MAIŠAS', 'KATEGORIJA'],
            ['CHANCE102ALLURING30', 'DIRBTINĖ ODA', 'M', '0.959', '0.0133', '0.01', '0.01', 'DIRBTINĖS ODOS'],
            ['DO/ERAS/BI-ELAST2115', 'DIRBTINĖ ODA', 'M', '1.099', '0.0133', '0.01', '0.01', 'DIRBTINĖS ODOS'],
            ['UNKNOWNCODE', 'X', 'M', '1', '0', '0', '0', 'X'],
        ]);

        $stats = app(ProductWeightExcelImporter::class)->import($path);

        $this->assertSame(3, $stats['rows']);
        $this->assertSame(2, $stats['updated']);
        $this->assertSame(['UNKNOWNCODE'], $stats['missing']);

        $byAlt->refresh();
        $this->assertSame(0.959, (float) $byAlt->weight);
        $this->assertSame(0.0133, (float) $byAlt->tube_weight);
        $this->assertSame(0.01, (float) $byAlt->box_weight);
        $this->assertSame(0.01, (float) $byAlt->bag_weight);

        $byDsv->refresh();
        $this->assertSame(1.099, (float) $byDsv->weight);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function writeWorkbook(array $rows): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $r => $cols) {
            foreach ($cols as $c => $value) {
                $sheet->setCellValue([$c + 1, $r + 1], $value);
            }
        }

        $path = storage_path('framework/testing/product-weights-'.uniqid('', true).'.xlsx');
        @mkdir(dirname($path), 0777, true);
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }
}
