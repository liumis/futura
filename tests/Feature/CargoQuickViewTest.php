<?php

namespace Tests\Feature;

use App\Enums\CargoStatus;
use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Filament\Admin\Resources\Cargos\Pages\ListCargos;
use App\Models\Cargo;
use App\Models\CargoItem;
use App\Models\Collection;
use App\Models\Color;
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
        $this->assertStringContainsString('Factory note', $html);
        $this->assertStringContainsString('Quick View Supplier', $html);
        $this->assertStringContainsString('CODE', $html);
        $this->assertStringContainsString('DESCRIPTION', $html);
        $this->assertStringContainsString('LIKUTIS M', $html);
        $this->assertStringContainsString('PLAUKIA M', $html);
        $this->assertStringContainsString('QTY (M)', $html);
        $this->assertStringContainsString('NOTES', $html);
        $this->assertStringNotContainsString('wire:change="updateQuickViewMeters', $html);
    }

    public function test_draft_quick_view_can_edit_quantities_and_notes(): void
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
        ]);
        CargoItem::query()->create([
            'cargo_id' => $cargo->id,
            'product_id' => $product->id,
            'amount' => 4,
            'self_cost' => 5,
            'notes' => 'old note',
        ]);

        Livewire::test(ListCargos::class)
            ->mountTableAction('quick_view', $cargo)
            ->call('updateQuickViewMeters', $product->id, 75)
            ->call('updateQuickViewNote', $product->id, 'mark fault visible outside')
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $item = $cargo->fresh()->cargoItems()->where('product_id', $product->id)->first();
        $this->assertNotNull($item);
        $this->assertSame(3, (int) $item->amount);
        $this->assertSame('mark fault visible outside', $item->notes);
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
        ]);
        CargoItem::query()->create([
            'cargo_id' => $cargo->id,
            'product_id' => $product->id,
            'amount' => 4,
            'self_cost' => 5,
            'notes' => 'keep note',
        ]);

        Livewire::test(ListCargos::class)
            ->mountTableAction('quick_view', $cargo)
            ->call('updateQuickViewMeters', $product->id, 100)
            ->call('updateQuickViewNote', $product->id, 'changed');

        $item = $cargo->fresh()->cargoItems()->where('product_id', $product->id)->first();
        $this->assertNotNull($item);
        $this->assertSame(4, (int) $item->amount);
        $this->assertSame('keep note', $item->notes);
    }
}
