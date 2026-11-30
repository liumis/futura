<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Package;
use App\Models\Product;
use App\Services\OrderPackageCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderPackageCalculatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_auto_pallet_count_from_items_on_palette(): void
    {
        $package = Package::query()->create([
            'name' => 'Standard',
            'items_on_palette' => 12,
            'total_weight' => 10,
            'plastic_weight' => 0.1,
            'cardboard_i_weight' => 0.2,
            'cardboard_ii_weight' => 0.3,
            'palette_weight' => 20,
        ]);

        $order = Order::factory()->create([
            'package_id' => $package->id,
            'pallet_count' => null,
        ]);
        $product = Product::factory()->create();
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => 35,
        ]);

        $stats = OrderPackageCalculator::calculate($order->fresh(['orderItems', 'package']));

        $this->assertSame(35, $stats['items']);
        $this->assertSame(3, $stats['palletes']); // ceil(35/12)
        $this->assertSame(60.0, $stats['wood']); // 3 * 20
    }

    public function test_pallet_count_override_wins_over_auto(): void
    {
        $package = Package::query()->create([
            'name' => 'Standard',
            'items_on_palette' => 12,
            'total_weight' => 10,
            'plastic_weight' => 0.1,
            'cardboard_i_weight' => 0.2,
            'cardboard_ii_weight' => 0.3,
            'palette_weight' => 20,
        ]);

        $order = Order::factory()->create([
            'package_id' => $package->id,
            'pallet_count' => 2,
        ]);
        $product = Product::factory()->create();
        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => 35,
        ]);

        $stats = OrderPackageCalculator::calculate($order->fresh(['orderItems', 'package']));

        $this->assertSame(2, $stats['palletes']);
        $this->assertSame(40.0, $stats['wood']); // 2 * 20
    }

    public function test_fulfillment_body_includes_stack_on_pallets(): void
    {
        $body = \App\Services\FulfillmentOrderMailer::buildBody(
            1,
            [10 => 2],
            null,
            2,
        );

        $this->assertStringContainsString('Stack on 2 pallet(s).', $body);
    }

    public function test_fulfillment_body_includes_warehouse_comment(): void
    {
        $body = \App\Services\FulfillmentOrderMailer::buildBody(
            1,
            [10 => 2],
            null,
            2,
            'Please stack on 2 pallets and mark fragile.',
        );

        $this->assertStringContainsString('Warehouse comment:', $body);
        $this->assertStringContainsString('Please stack on 2 pallets and mark fragile.', $body);
    }
}
