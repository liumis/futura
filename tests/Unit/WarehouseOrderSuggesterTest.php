<?php

namespace Tests\Unit;

use App\Enums\CargoStatus;
use App\Models\Cargo;
use App\Models\CargoItem;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\ColorReorderPolicy;
use App\Services\WarehouseOrderSuggester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WarehouseOrderSuggesterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        ColorReorderPolicy::clearCache();
    }

    public function test_order_meters_fills_up_to_order_up_to_with_moq(): void
    {
        // need 210 → ceil to 225 with roll 25, still under moq 300 → 300
        $this->assertSame(300.0, WarehouseOrderSuggester::orderMeters(90, 300, 300, 25));

        // need 400 → 400 (above moq)
        $this->assertSame(400.0, WarehouseOrderSuggester::orderMeters(100, 500, 300, 25));
    }

    public function test_must_order_skips_when_on_order_covers_limit(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Suggest Cover Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'UniqueCoverColl',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '9001',
            'color_name' => 'Cover',
            'recommended_stock' => 200,
            'default_order' => 10,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'COVER9001-30',
            'current_amount' => 2, // 60m stock
        ]);

        $cargo = Cargo::query()->create([
            'supplier_id' => $supplier->id,
            'status' => CargoStatus::Ordered,
            'date_shipped' => now()->toDateString(),
            'estimated_arrival' => now()->addWeeks(2)->toDateString(),
        ]);
        CargoItem::query()->create([
            'cargo_id' => $cargo->id,
            'product_id' => $product->id,
            'amount' => 6, // 180m on order → position 240 >= 200
            'self_cost' => 0,
        ]);

        $result = WarehouseOrderSuggester::mustOrderForSupplier((int) $supplier->id);

        $this->assertSame([], $result['amounts']);
    }

    public function test_must_order_prefills_qty_and_default_note(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Suggest Must Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'UniqueMustColl',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '9002',
            'color_name' => 'Must',
            'recommended_stock' => 200,
            'default_order' => 10,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'MUST9002-30',
            'current_amount' => 2, // 60m < 200
        ]);

        $result = WarehouseOrderSuggester::mustOrderForSupplier((int) $supplier->id);

        $this->assertArrayHasKey((string) $product->id, $result['amounts']);
        $this->assertGreaterThan(0, $result['amounts'][(string) $product->id]);
        $this->assertSame(
            WarehouseOrderSuggester::DEFAULT_NOTE,
            $result['notes'][(string) $product->id],
        );
    }

    public function test_must_order_skips_colors_that_are_not_auto_checked(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Suggest Unchecked Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'UniqueUncheckedColl',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '9003',
            'color_name' => 'Skip',
            'recommended_stock' => 200,
            'default_order' => 10,
            'auto_checked_order' => false,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'SKIP9003-30',
            'current_amount' => 1,
        ]);

        $result = WarehouseOrderSuggester::mustOrderForSupplier((int) $supplier->id);

        $this->assertArrayNotHasKey((string) $product->id, $result['amounts']);
        $suggestion = collect($result['suggestions'])->firstWhere('product_id', (int) $product->id);
        $this->assertIsArray($suggestion);
        $this->assertFalse((bool) $suggestion['auto_checked']);
        $this->assertTrue((bool) $suggestion['must']);
    }

    public function test_must_order_skips_collections_that_are_not_auto_checked(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Suggest Unchecked Collection Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'UniqueUncheckedCollection',
            'supplier_id' => $supplier->id,
            'auto_checked_order' => false,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '9004',
            'color_name' => 'SkipCollection',
            'recommended_stock' => 200,
            'default_order' => 10,
            'auto_checked_order' => true,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'SKIPCOLL9004-30',
            'current_amount' => 1,
        ]);

        $result = WarehouseOrderSuggester::mustOrderForSupplier((int) $supplier->id);

        $this->assertArrayNotHasKey((string) $product->id, $result['amounts']);
        $suggestion = collect($result['suggestions'])->firstWhere('product_id', (int) $product->id);
        $this->assertIsArray($suggestion);
        $this->assertFalse((bool) $suggestion['auto_checked']);
        $this->assertTrue((bool) $suggestion['must']);
    }
}
