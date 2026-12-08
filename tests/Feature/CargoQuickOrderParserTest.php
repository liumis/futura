<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\CargoQuickOrderParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CargoQuickOrderParserTest extends TestCase
{
    use RefreshDatabase;

    public function test_parses_collection_header_with_color_code_and_name_lines(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Header Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $black = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '101',
            'color_name' => 'Black',
        ]);
        $arctic = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '102',
            'color_name' => 'Arctic',
        ]);
        $blackProduct = Product::factory()->create([
            'color_id' => $black->id,
            'name' => '30',
            'product_code' => 'AG101BLACK-30',
            'current_amount' => 12,
        ]);
        $arcticProduct = Product::factory()->create([
            'color_id' => $arctic->id,
            'name' => '30',
            'product_code' => 'AG102ARCTIC-30',
            'current_amount' => 8,
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse(
            "agnona\n101 - 10\nArctic - 20\n",
            $supplier->id,
        );

        $this->assertCount(2, $lines);

        $byId = collect($lines)->keyBy('product_id');
        $this->assertTrue($byId[$blackProduct->id]['matched']);
        $this->assertSame(10, $byId[$blackProduct->id]['amount']);
        $this->assertTrue($byId[$arcticProduct->id]['matched']);
        $this->assertSame(20, $byId[$arcticProduct->id]['amount']);
    }

    public function test_parses_collection_color_code_and_quantity(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Color Code Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '101',
            'color_name' => 'Black',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG101BLACK-30',
            'alternative_code' => 'AGNONA101BLACK30',
            'current_amount' => 40,
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse(
            "agnona 101 - 10\n",
            $supplier->id,
        );

        $this->assertCount(1, $lines);
        $this->assertTrue($lines[0]['matched']);
        $this->assertSame($product->id, $lines[0]['product_id']);
        $this->assertSame(10, $lines[0]['amount']);
        $this->assertStringContainsString('101', $lines[0]['label']);
    }

    public function test_parses_excel_style_code_with_quantity(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Test Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '102',
            'color_name' => 'Arctic',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG102ARCTIC-30',
            'alternative_code' => 'AGNONA102ARCTIC30',
            'current_amount' => 570,
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse(
            "AGNONA102ARCTIC30 — 3 vnt\n",
            $supplier->id,
        );

        $this->assertCount(1, $lines);
        $this->assertTrue($lines[0]['matched']);
        $this->assertSame($product->id, $lines[0]['product_id']);
        $this->assertSame(3, $lines[0]['amount']);
        $this->assertSame(570, $lines[0]['stock']);
        $this->assertSame(30.0, $lines[0]['size_meters']);
    }

    public function test_parses_internal_code_and_merges_duplicates(): void
    {
        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '102',
            'color_name' => 'Arctic',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG102ARCTIC-30',
            'alternative_code' => 'AGNONA102ARCTIC30',
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse(
            "AG102ARCTIC-30 2\nAGNONA102ARCTIC30 — 1 vnt",
        );

        $this->assertCount(1, $lines);
        $this->assertSame($product->id, $lines[0]['product_id']);
        $this->assertSame(3, $lines[0]['amount']);
    }

    public function test_converts_meters_to_rolls_when_size_known(): void
    {
        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '102',
            'color_name' => 'Arctic',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG102ARCTIC-30',
            'alternative_code' => 'AGNONA102ARCTIC30',
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse(
            'AGNONA102ARCTIC30 — 90 m',
        );

        $this->assertCount(1, $lines);
        $this->assertSame($product->id, $lines[0]['product_id']);
        $this->assertSame(3, $lines[0]['amount']);
    }

    public function test_summary_lists_matched_lines(): void
    {
        $parser = app(CargoQuickOrderParser::class);
        $summary = $parser->summary([
            [
                'matched' => true,
                'code' => 'AGNONA102ARCTIC30',
                'amount' => 3,
                'unit' => 'rolls',
            ],
            [
                'matched' => false,
                'code' => 'UNKNOWN',
                'amount' => 1,
                'unit' => 'vnt',
            ],
        ]);

        $this->assertStringContainsString('Užsakymas:', $summary);
        $this->assertStringContainsString('AGNONA102ARCTIC30 — 3 rolls', $summary);
        $this->assertStringNotContainsString('UNKNOWN', $summary);
    }

    public function test_does_not_match_catalog_products(): void
    {
        $catalog = Product::factory()->catalog()->create([
            'name' => 'Sample Book',
            'product_code' => 'CATALOG-SAMPLE-BOOK',
            'alternative_code' => 'CATALOGSAMPLEBOOK',
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse(
            'CATALOGSAMPLEBOOK — 2 vnt',
        );

        $this->assertTrue(
            collect($lines)->every(fn (array $line): bool => (int) ($line['product_id'] ?? 0) !== $catalog->id),
        );
    }

    public function test_fuzzy_collection_typo_needs_confirmation(): void
    {
        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '101',
            'color_name' => 'Black',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '25',
            'product_code' => 'AG101BLACK-25',
            'current_amount' => 5,
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse("agnana\n101 - 2\n");

        $this->assertCount(1, $lines);
        $this->assertTrue($lines[0]['matched']);
        $this->assertSame($product->id, $lines[0]['product_id']);
        $this->assertSame(2, $lines[0]['amount']);
        $this->assertContains($lines[0]['confidence'], ['medium', 'low']);
        $this->assertTrue($lines[0]['needs_confirmation']);
        $this->assertNotSame('', $lines[0]['warning']);
    }

    public function test_rit_unit_and_bare_qty_are_items_not_meters(): void
    {
        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '102',
            'color_name' => 'Arctic',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '25',
            'product_code' => 'AG102ARCTIC-25',
            'alternative_code' => 'AGNONA102ARCTIC25',
        ]);

        $parser = app(CargoQuickOrderParser::class);

        $ritLines = $parser->parse("agnona\n102 - 3 rit\n");
        $this->assertSame($product->id, $ritLines[0]['product_id']);
        $this->assertSame(3, $ritLines[0]['amount']);

        $bareLines = $parser->parse("agnona\n102 - 50\n");
        $this->assertSame($product->id, $bareLines[0]['product_id']);
        // Orders are items — bare 50 stays 50 rolls, not meters.
        $this->assertSame(50, $bareLines[0]['amount']);
    }

    public function test_parses_short_code_color_and_full_roll(): void
    {
        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $navy = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '135',
            'color_name' => 'Navy',
        ]);
        $nautic = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '133',
            'color_name' => 'Nautic',
        ]);
        $navyProduct = Product::factory()->create([
            'color_id' => $navy->id,
            'name' => '30',
            'product_code' => 'AG135-30',
            'alternative_code' => 'AGNONA135NAVY30',
            'current_amount' => 4,
        ]);
        $nauticProduct = Product::factory()->create([
            'color_id' => $nautic->id,
            'name' => '30',
            'product_code' => 'AG133-30',
            'alternative_code' => 'AGNONA133NAUTIC30',
            'current_amount' => 2,
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse(
            "AG135 NAVY – 1 full roll\n- AG133 NAUTIC – 1 full roll\n",
        );

        $this->assertCount(2, $lines);
        $byId = collect($lines)->keyBy('product_id');
        $this->assertTrue($byId[$navyProduct->id]['matched']);
        $this->assertSame(1, $byId[$navyProduct->id]['amount']);
        $this->assertTrue($byId[$nauticProduct->id]['matched']);
        $this->assertSame(1, $byId[$nauticProduct->id]['amount']);
    }

    public function test_parses_glued_collection_code_without_eating_digits(): void
    {
        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $navy = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '135',
            'color_name' => 'Navy',
        ]);
        $shark = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '126',
            'color_name' => 'Shark',
        ]);
        $navyProduct = Product::factory()->create([
            'color_id' => $navy->id,
            'name' => '30',
            'product_code' => 'AG135-30',
            'alternative_code' => 'AGNONA135NAVY30',
            'current_amount' => 4,
        ]);
        $sharkProduct = Product::factory()->create([
            'color_id' => $shark->id,
            'name' => '30',
            'product_code' => 'AG126-30',
            'alternative_code' => 'AGNONA126SHARK30',
            'current_amount' => 3,
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse(
            "AGnona135 NAVY – 1 full roll\n- AGnona126 SHARK – 1 full roll\n",
        );

        $this->assertCount(2, $lines);
        $byId = collect($lines)->keyBy('product_id');
        $this->assertSame(1, $byId[$navyProduct->id]['amount']);
        $this->assertSame(1, $byId[$sharkProduct->id]['amount']);
    }

    public function test_defaults_missing_qty_to_one_and_reads_word_qty(): void
    {
        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '135',
            'color_name' => 'Navy',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG135-30',
            'alternative_code' => 'AGNONA135NAVY30',
            'current_amount' => 4,
        ]);

        $parser = app(CargoQuickOrderParser::class);

        $bare = $parser->parse('AG135 NAVY');
        $this->assertCount(1, $bare);
        $this->assertSame($product->id, $bare[0]['product_id']);
        $this->assertSame(1, $bare[0]['amount']);

        $word = $parser->parse('AG135 NAVY single itm');
        $this->assertCount(1, $word);
        $this->assertSame($product->id, $word[0]['product_id']);
        $this->assertSame(1, $word[0]['amount']);
    }

    public function test_rit_prefers_30m_roll_over_25m_to_clear_stock(): void
    {
        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '101',
            'color_name' => 'White',
        ]);
        $roll25 = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '25',
            'product_code' => 'AG101WHITE-25',
            'alternative_code' => 'AGNONA101WHITE25',
            'current_amount' => 40,
        ]);
        $roll30 = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG101WHITE-30',
            'alternative_code' => 'AGNONA101WHITE30',
            'current_amount' => 2,
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse("Agnona 101 White – 1 rit\n");

        $this->assertCount(1, $lines);
        $this->assertTrue($lines[0]['matched']);
        $this->assertSame($roll30->id, $lines[0]['product_id']);
        $this->assertSame(1, $lines[0]['amount']);
        $this->assertSame(30.0, $lines[0]['size_meters']);
        $this->assertNotSame($roll25->id, $lines[0]['product_id']);
    }

    public function test_rit_falls_back_to_25m_when_30m_has_no_stock(): void
    {
        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '117',
            'color_name' => 'Chestnut',
        ]);
        $roll25 = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '25',
            'product_code' => 'AG117CHESTNUT-25',
            'alternative_code' => 'AGNONA117CHESTNUT25',
            'current_amount' => 5,
        ]);
        Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG117CHESTNUT-30',
            'alternative_code' => 'AGNONA117CHESTNUT30',
            'current_amount' => 0,
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse("Agnona 117 Chestnut – 1 rit\n");

        $this->assertCount(1, $lines);
        $this->assertSame($roll25->id, $lines[0]['product_id']);
        $this->assertSame(25.0, $lines[0]['size_meters']);
    }

    public function test_unconfirmed_soft_matches_helper(): void
    {
        $parser = app(CargoQuickOrderParser::class);
        $pending = $parser->unconfirmedSoftMatches([
            [
                'matched' => true,
                'needs_confirmation' => true,
                'confirmed' => false,
                'amount' => 2,
            ],
            [
                'matched' => true,
                'needs_confirmation' => true,
                'confirmed' => true,
                'amount' => 1,
            ],
        ]);

        $this->assertCount(1, $pending);
    }

    public function test_parses_multiple_positions_on_one_line(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Multi Line Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $black = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '101',
            'color_name' => 'Black',
        ]);
        $arctic = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '102',
            'color_name' => 'Arctic',
        ]);
        $blackProduct = Product::factory()->create([
            'color_id' => $black->id,
            'name' => '30',
            'product_code' => 'AG101BLACK-30',
            'current_amount' => 12,
        ]);
        $arcticProduct = Product::factory()->create([
            'color_id' => $arctic->id,
            'name' => '30',
            'product_code' => 'AG102ARCTIC-30',
            'current_amount' => 8,
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse(
            "agnona\n101 - 2, 102 - 3\n",
            $supplier->id,
        );

        $this->assertCount(2, $lines);
        $byId = collect($lines)->keyBy('product_id');
        $this->assertSame(2, $byId[$blackProduct->id]['amount']);
        $this->assertSame(3, $byId[$arcticProduct->id]['amount']);
    }

    public function test_parses_line_with_trailing_comma(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Trailing Comma Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '101',
            'color_name' => 'Black',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG101BLACK-30',
            'current_amount' => 40,
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse(
            "agnona\n101 - 10,\n",
            $supplier->id,
        );

        $this->assertCount(1, $lines);
        $this->assertTrue($lines[0]['matched']);
        $this->assertSame($product->id, $lines[0]['product_id']);
        $this->assertSame(10, $lines[0]['amount']);
    }

    public function test_keeps_decimal_comma_as_single_quantity(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Decimal Comma Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '101',
            'color_name' => 'Black',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG101BLACK-30',
            'current_amount' => 40,
        ]);

        $lines = app(CargoQuickOrderParser::class)->parse(
            "agnona\n101 - 2,5 rit\n",
            $supplier->id,
        );

        $this->assertCount(1, $lines);
        $this->assertSame($product->id, $lines[0]['product_id']);
        $this->assertSame(3, $lines[0]['amount']); // 2.5 rounds to 3 rolls
    }

    public function test_supplier_product_ids_exclude_catalog(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Leather Only Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '102',
            'color_name' => 'Arctic',
        ]);
        $leather = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG102ARCTIC-30',
        ]);
        $catalog = Product::factory()->catalog()->create([
            'name' => 'Catalog item',
            'product_code' => 'CAT-ITEM-1',
        ]);

        $ids = CargoResource::productIdsForSupplier($supplier->id);

        $this->assertContains($leather->id, $ids);
        $this->assertNotContains($catalog->id, $ids);
    }
}
