<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Color;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\WarehouseOrderMailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WarehouseOrderMailerItemsListTest extends TestCase
{
    use RefreshDatabase;

    public function test_items_list_puts_product_code_in_own_column(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Mayur']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_name' => 'Coffee',
            'color_code' => '109',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG109-30',
            'alternative_code' => 'AGNONA109COFFEE30',
            'dsv_code' => null,
        ]);

        $list = WarehouseOrderMailer::formatItemsList([
            $product->id => 1,
        ]);

        $this->assertStringContainsString('AGNONA109COFFEE30', $list);
        $this->assertStringContainsString('Agnona: Coffee (109)', $list);
        $this->assertMatchesRegularExpression('/\|\s*Item\s*\|\s*Code\s*\|\s*Qty\s*\|/', $list);
        $this->assertMatchesRegularExpression('/\|\s*-+\s*\|\s*-+\s*\|\s*-+\s*\|/', $list);
        $this->assertMatchesRegularExpression('/\|\s*Agnona: Coffee \(109\)\s*\|\s*AGNONA109COFFEE30\s*\|\s*1\s*\|/', $list);
        $this->assertStringNotContainsString('AG109-30', $list);
        $this->assertStringNotContainsString('Comment', $list);

        $html = WarehouseOrderMailer::enrichPlainBodyWithHtmlTables(
            "Hello\n\n".$list."\n\nThanks"
        );
        $this->assertStringContainsString('<table', $html);
        $this->assertStringContainsString('<th', $html);
        $this->assertStringContainsString('AGNONA109COFFEE30', $html);
        $this->assertStringContainsString('<td', $html);
        $this->assertStringContainsString('Hello', $html);
    }

    public function test_items_list_includes_line_comment_column_when_notes_present(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Mayur']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_name' => 'Coffee',
            'color_code' => '109',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG109-30',
            'alternative_code' => 'AGNONA109COFFEE30',
            'dsv_code' => null,
        ]);

        $list = WarehouseOrderMailer::formatItemsList(
            [$product->id => 1],
            [$product->id => '...'],
        );

        $this->assertMatchesRegularExpression('/\|\s*Item\s*\|\s*Code\s*\|\s*Qty\s*\|\s*Comment\s*\|/', $list);
        $this->assertMatchesRegularExpression(
            '/\|\s*Agnona: Coffee \(109\)\s*\|\s*AGNONA109COFFEE30\s*\|\s*1\s*\|\s*\.\.\.\s*\|/',
            $list,
        );

        $html = WarehouseOrderMailer::enrichPlainBodyWithHtmlTables($list);
        $this->assertStringContainsString('Comment', $html);
        $this->assertStringContainsString('...', $html);
    }

    public function test_items_list_appends_collection_warehouse_notes(): void
    {
        $supplier = Supplier::query()->create(['name' => 'Mayur']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
            'warehouse_note' => 'Ship hanging, no fold',
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_name' => 'Coffee',
            'color_code' => '109',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG109-30',
            'alternative_code' => 'AGNONA109COFFEE30',
            'dsv_code' => null,
        ]);

        $list = WarehouseOrderMailer::formatItemsList([
            $product->id => 2,
        ]);

        $this->assertStringContainsString('Collection notes:', $list);
        $this->assertStringContainsString('- Agnona: Ship hanging, no fold', $list);
        $this->assertStringContainsString('AGNONA109COFFEE30', $list);
    }
}
