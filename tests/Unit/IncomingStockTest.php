<?php

namespace Tests\Unit;

use App\Enums\CargoStatus;
use App\Models\Cargo;
use App\Models\CargoItem;
use App\Models\Product;
use App\Services\IncomingStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncomingStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_unreceived_factory_orders_are_grouped_by_shipment_in_meters(): void
    {
        $product = Product::factory()->create([
            'name' => '25',
            'product_code' => 'INCOMING-25',
            'current_amount' => 4,
        ]);

        $shipped = Cargo::query()->create([
            'tracking' => '9611000208',
            'status' => CargoStatus::Shipped,
            'date_shipped' => '2026-11-01',
            'estimated_arrival' => '2026-11-17',
        ]);
        CargoItem::query()->create([
            'cargo_id' => $shipped->id,
            'product_id' => $product->id,
            'amount' => 32,
            'self_cost' => 0,
        ]);

        $ordered = Cargo::query()->create([
            'tracking' => '9611000186',
            'status' => CargoStatus::Ordered,
            'date_shipped' => '2026-10-01',
            'estimated_arrival' => '2026-10-22',
        ]);
        CargoItem::query()->create([
            'cargo_id' => $ordered->id,
            'product_id' => $product->id,
            'amount' => 48,
            'self_cost' => 0,
        ]);

        $received = Cargo::query()->create([
            'tracking' => '9611000188',
            'status' => CargoStatus::Received,
            'date_shipped' => '2026-09-01',
            'estimated_arrival' => '2026-10-23',
        ]);
        CargoItem::query()->create([
            'cargo_id' => $received->id,
            'product_id' => $product->id,
            'amount' => 10,
            'self_cost' => 0,
        ]);

        $incoming = IncomingStock::load();
        $labels = array_column($incoming->shipments(), 'label');

        $this->assertSame(['9611000186', '9611000208'], $labels);
        $this->assertSame(['OCT22', 'NOV17'], array_column($incoming->shipments(), 'eta'));
        $this->assertSame(1200.0, $incoming->metersFor((int) $product->id, (int) $ordered->id));
        $this->assertSame(800.0, $incoming->metersFor((int) $product->id, (int) $shipped->id));
        $this->assertSame(0.0, $incoming->metersFor((int) $product->id, (int) $received->id));
        $this->assertSame(2000.0, $incoming->totalMetersFor((int) $product->id));
    }

    public function test_draft_without_tracking_uses_factory_order_label(): void
    {
        $product = Product::factory()->create([
            'name' => '30',
            'product_code' => 'INCOMING-DRAFT',
        ]);

        $draft = Cargo::query()->create([
            'tracking' => null,
            'status' => CargoStatus::Draft,
            'date_shipped' => '2026-12-01',
            'estimated_arrival' => '2026-12-20',
        ]);
        CargoItem::query()->create([
            'cargo_id' => $draft->id,
            'product_id' => $product->id,
            'amount' => 2,
            'self_cost' => 0,
        ]);

        $incoming = IncomingStock::load();

        $this->assertSame(['Factory order #'.$draft->id], array_column($incoming->shipments(), 'label'));
        $this->assertSame(60.0, $incoming->totalMetersFor((int) $product->id));
    }
}
