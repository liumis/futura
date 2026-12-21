<?php

namespace Tests\Feature;

use App\Enums\CargoStatus;
use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Filament\Admin\Resources\Cargos\Pages\EditCargo;
use App\Filament\Admin\Resources\Cargos\Pages\ListCargos;
use App\Models\Cargo;
use App\Models\CargoItem;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Services\WarehouseOrderSuggester;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CargoDraftCancelTest extends TestCase
{
    use RefreshDatabase;

    public function test_draft_factory_order_can_be_cancelled_from_the_list(): void
    {
        $this->actingAsAdmin();

        $draft = Cargo::factory()->create([
            'status' => CargoStatus::Draft,
            'tracking' => 'DRAFT-CANCEL',
        ]);
        $ordered = Cargo::factory()->create([
            'status' => CargoStatus::Ordered,
            'tracking' => 'ORDERED-KEEP',
        ]);

        Livewire::test(ListCargos::class)
            ->assertTableActionVisible('cancelDraft', $draft)
            ->assertTableActionHidden('cancelDraft', $ordered)
            ->callTableAction('cancelDraft', $draft)
            ->assertHasNoTableActionErrors();

        $this->assertNull(Cargo::query()->find($draft->id));
        $this->assertSame(0, CargoItem::query()->where('cargo_id', $draft->id)->count());
        $this->assertNotNull(Cargo::query()->find($ordered->id));
    }

    public function test_draft_factory_order_can_be_cancelled_from_the_edit_page(): void
    {
        $this->actingAsAdmin();

        $draft = Cargo::factory()->create([
            'status' => CargoStatus::Draft,
        ]);

        Livewire::test(EditCargo::class, ['record' => $draft->getKey()])
            ->assertActionVisible('cancelDraft')
            ->assertActionHidden('delete')
            ->callAction('cancelDraft')
            ->assertHasNoActionErrors()
            ->assertRedirect();

        $this->assertNull(Cargo::query()->find($draft->id));
    }

    public function test_cancelling_a_draft_returns_quantities_to_auto_order(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Cancel Auto Order Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '106',
            'color_name' => 'Sand',
            'recommended_stock' => 200,
            'default_order' => 12,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '25',
            'product_code' => 'AGNONA106SAND25',
            'current_amount' => 1,
        ]);

        $draft = Cargo::query()->create([
            'supplier_id' => $supplier->id,
            'status' => CargoStatus::Draft,
            'date_shipped' => now()->toDateString(),
            'estimated_arrival' => now()->addWeeks(2)->toDateString(),
        ]);
        CargoItem::query()->create([
            'cargo_id' => $draft->id,
            'product_id' => $product->id,
            'amount' => 8,
            'self_cost' => 0,
        ]);

        $this->assertSame([], WarehouseOrderSuggester::mustOrderForSupplier((int) $supplier->id)['amounts']);

        Livewire::test(ListCargos::class)
            ->assertOk()
            ->callTableAction('cancelDraft', $draft)
            ->assertHasNoTableActionErrors()
            ->assertRedirect(CargoResource::getUrl('create').'?'.http_build_query([
                'auto_order' => 1,
                'supplier_id' => $supplier->id,
            ]));

        $this->assertNull(Cargo::query()->find($draft->id));
        $this->assertArrayHasKey(
            (string) $product->id,
            WarehouseOrderSuggester::mustOrderForSupplier((int) $supplier->id)['amounts'],
        );
    }

    public function test_update_status_can_cancel_a_draft_and_reopen_auto_order(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Status Cancel Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '106',
            'color_name' => 'Sand',
            'recommended_stock' => 200,
            'default_order' => 12,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '25',
            'product_code' => 'AGNONA106SAND25',
            'current_amount' => 1,
        ]);

        $draft = Cargo::query()->create([
            'supplier_id' => $supplier->id,
            'status' => CargoStatus::Draft,
            'date_shipped' => now()->toDateString(),
            'estimated_arrival' => now()->addWeeks(2)->toDateString(),
        ]);
        CargoItem::query()->create([
            'cargo_id' => $draft->id,
            'product_id' => $product->id,
            'amount' => 8,
            'self_cost' => 0,
        ]);

        $this->assertArrayHasKey('cancel', CargoResource::statusUpdateOptions($draft));
        $this->assertSame([], WarehouseOrderSuggester::mustOrderForSupplier((int) $supplier->id)['amounts']);

        Livewire::test(ListCargos::class)
            ->assertOk()
            ->mountTableAction('changeStatus', $draft)
            ->setTableActionData([
                'status' => 'cancel',
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertRedirect(CargoResource::getUrl('create').'?'.http_build_query([
                'auto_order' => 1,
                'supplier_id' => $supplier->id,
            ]));

        $this->assertNull(Cargo::query()->find($draft->id));
        $this->assertArrayHasKey(
            (string) $product->id,
            WarehouseOrderSuggester::mustOrderForSupplier((int) $supplier->id)['amounts'],
        );
    }

    public function test_update_status_does_not_offer_cancel_for_an_ordered_factory_order(): void
    {
        $this->actingAsAdmin();

        $ordered = Cargo::factory()->create([
            'status' => CargoStatus::Ordered,
        ]);

        $this->assertArrayNotHasKey('cancel', CargoResource::statusUpdateOptions($ordered));

        Livewire::test(ListCargos::class)
            ->mountTableAction('changeStatus', $ordered)
            ->setTableActionData([
                'status' => 'cancel',
            ])
            ->callMountedTableAction()
            ->assertHasTableActionErrors(['status']);

        $this->assertNotNull(Cargo::query()->find($ordered->id));
        $this->assertSame(CargoStatus::Ordered, $ordered->fresh()->status);
    }

    public function test_ordered_factory_order_keeps_delete_and_hides_cancel(): void
    {
        $this->actingAsAdmin();

        $ordered = Cargo::factory()->create([
            'status' => CargoStatus::Ordered,
        ]);

        Livewire::test(EditCargo::class, ['record' => $ordered->getKey()])
            ->assertActionHidden('cancelDraft')
            ->assertActionVisible('delete');
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');

        $admin = User::factory()->create(['email' => 'admin-cargo-draft-cancel@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
