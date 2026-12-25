<?php

namespace Tests\Feature;

use App\Enums\CargoStatus;
use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Filament\Admin\Resources\Cargos\Pages\CreateCargo;
use App\Filament\Admin\Resources\Cargos\Pages\ListCargos;
use App\Models\Cargo;
use App\Models\CargoItem;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CargoQuickViewTest extends TestCase
{
    use RefreshDatabase;

    public function test_warehouse_orders_list_can_open_quick_view_modal(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-cargo-qv@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $supplier = Supplier::query()->create(['name' => 'Quick View Supplier']);
        $product = Product::factory()->create([
            'product_code' => 'QV-CODE-30',
            'name' => '30m',
        ]);

        $cargo = Cargo::factory()->create([
            'supplier_id' => $supplier->id,
            'tracking' => 'QV-INV-001',
            'tracking_number' => 'TRACK-999',
            'status' => CargoStatus::Shipped,
            'shipping_cost' => 10,
            'comment' => 'Factory note',
        ]);

        CargoItem::factory()->create([
            'cargo_id' => $cargo->id,
            'product_id' => $product->id,
            'amount' => 4,
            'self_cost' => 5.07,
            'notes' => 'Factory note',
        ]);

        // Factory may have created extra items — keep only our line for a clean assertion.
        $cargo->cargoItems()->where('product_id', '!=', $product->id)->delete();

        $lines = CargoResource::cargoLineItemsSummary($cargo->fresh());
        $this->assertCount(1, $lines);
        $this->assertSame('QV-CODE-30', $lines[0]['product_code']);
        $this->assertSame(4, $lines[0]['amount']);

        Livewire::test(ListCargos::class)
            ->assertOk()
            ->assertSee('Quick view')
            ->assertSee('QV-INV-001')
            ->assertTableActionVisible('quick_view', $cargo)
            ->mountTableAction('quick_view', $cargo);

        $html = view('filament.admin.components.cargo-items-quick-view', [
            'cargo' => $cargo->fresh([
                'supplier',
                'cargoItems.product.productType',
                'cargoItems.product.color.collection',
            ]),
        ])->render();

        $this->assertStringContainsString('QV-INV-001', $html);
        $this->assertStringContainsString('TRACK-999', $html);
        $this->assertStringContainsString('QV-CODE-30', $html);
        $this->assertStringContainsString('Quick View Supplier', $html);
        $this->assertStringContainsString('CODE', $html);
        $this->assertStringContainsString('DESCRIPTION', $html);
        $this->assertStringContainsString('LIKUTIS M', $html);
        $this->assertStringContainsString('ARRIVING M', $html);
        $this->assertStringNotContainsString('PLAUKIA M', $html);
        $this->assertStringContainsString('QTY (M)', $html);
        $this->assertStringContainsString('Comment', $html);
        $this->assertStringContainsString('Factory note', $html);
        $this->assertStringNotContainsString('wire:change="updateQuickViewMeters', $html);
    }

    public function test_factory_order_screens_show_month_forecast_like_the_old_layout(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-cargo-forecast@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);
        CargoResource::setCostContext(null);

        $supplier = Supplier::query()->create(['name' => 'Forecast Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Eraser',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '2115',
            'color_name' => 'Beige',
            'recommended_stock' => 240,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'product_code' => 'ERASER2115BE25',
            'name' => '25',
            'current_amount' => 0,
        ]);

        $order = Order::factory()->create([
            'status' => OrderStatus::Completed,
            'order_date' => now()->toDateString(),
            'user_id' => $admin->id,
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => 48, // 1200 m / 12 months = 100 m per month
        ]);

        $cargo = Cargo::query()->create([
            'supplier_id' => $supplier->id,
            'status' => CargoStatus::Draft,
            'date_shipped' => now()->toDateString(),
            'estimated_arrival' => now()->addWeeks(2)->toDateString(),
        ]);
        CargoItem::query()->create([
            'cargo_id' => $cargo->id,
            'product_id' => $product->id,
            'amount' => 4,
            'self_cost' => 5,
            'notes' => 'mark fault visible outside',
        ]);

        $html = view('filament.admin.components.cargo-items-quick-view', [
            'cargo' => $cargo->fresh([
                'supplier',
                'cargoItems.product.color.collection',
            ]),
        ])->render();

        $this->assertStringContainsString('0 MEN.', $html);
        $this->assertStringContainsString('užteks ~0 mėn.', $html);
        $this->assertStringContainsString('vid. 100 m/mėn.', $html);
        $this->assertStringContainsString('ritinys 25 m', $html);

        $collections = CargoResource::cargoOrderCollectionsForSupplier((int) $supplier->id);
        $listHtml = view('filament.admin.components.cargo-order-products', [
            'collections' => $collections,
            'amounts' => [],
            'costs' => [],
            'notes' => [],
        ])->render();

        // The draft factory order is still incoming, so cover is 100 m / 100 m per month.
        $this->assertStringContainsString('1 MEN.', $listHtml);
        $this->assertStringContainsString('užteks ~1 mėn.', $listHtml);

        Livewire::test(CreateCargo::class)
            ->fillForm(['supplier_id' => $supplier->id])
            ->assertSee('1 MEN.');
    }

    public function test_draft_quick_view_can_edit_quantities_and_comment(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-cargo-qv-edit@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $supplier = Supplier::query()->create(['name' => 'Editable Order Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'recommended_stock' => 0,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'product_code' => 'EDIT-CODE-25',
            'name' => '25',
            'current_amount' => 40,
        ]);

        $cargo = Cargo::query()->create([
            'supplier_id' => $supplier->id,
            'status' => CargoStatus::Draft,
            'date_shipped' => now()->toDateString(),
            'estimated_arrival' => now()->addWeeks(2)->toDateString(),
            'comment' => 'old note',
        ]);
        CargoItem::query()->create([
            'cargo_id' => $cargo->id,
            'product_id' => $product->id,
            'amount' => 4,
            'self_cost' => 5,
        ]);

        Livewire::test(ListCargos::class)
            ->mountTableAction('quick_view', $cargo)
            ->call('updateQuickViewMeters', $product->id, 75)
            ->call('updateQuickViewComment', 'mark fault visible outside')
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $fresh = $cargo->fresh();
        $item = $fresh?->cargoItems()->where('product_id', $product->id)->first();
        $this->assertNotNull($item);
        $this->assertSame(3, (int) $item->amount);
        $this->assertSame('mark fault visible outside', $fresh?->comment);
    }

    public function test_shipped_quick_view_does_not_save_line_edits(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-cargo-qv-locked@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $supplier = Supplier::query()->create(['name' => 'Locked Order Supplier']);
        $product = Product::factory()->create([
            'product_code' => 'LOCK-CODE-25',
            'name' => '25',
        ]);

        $cargo = Cargo::query()->create([
            'supplier_id' => $supplier->id,
            'status' => CargoStatus::Shipped,
            'date_shipped' => now()->toDateString(),
            'estimated_arrival' => now()->addWeeks(2)->toDateString(),
            'comment' => 'keep note',
        ]);
        CargoItem::query()->create([
            'cargo_id' => $cargo->id,
            'product_id' => $product->id,
            'amount' => 4,
            'self_cost' => 5,
        ]);

        Livewire::test(ListCargos::class)
            ->mountTableAction('quick_view', $cargo)
            ->call('updateQuickViewMeters', $product->id, 100)
            ->call('updateQuickViewComment', 'changed');

        $fresh = $cargo->fresh();
        $item = $fresh?->cargoItems()->where('product_id', $product->id)->first();
        $this->assertNotNull($item);
        $this->assertSame(4, (int) $item->amount);
        $this->assertSame('keep note', $fresh?->comment);
    }
}
