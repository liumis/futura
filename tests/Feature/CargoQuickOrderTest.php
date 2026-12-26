<?php

namespace Tests\Feature;

use App\Enums\CargoStatus;
use App\Filament\Admin\Resources\Cargos\Pages\CreateCargo;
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

class CargoQuickOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_cargo_has_quick_order_action(): void
    {
        $this->actingAsAdmin();

        Livewire::test(CreateCargo::class)
            ->assertOk()
            ->assertSee('Comment')
            ->assertActionExists('quickOrder')
            ->assertActionExists('autoOrder')
            ->assertActionExists('expandOrderCart')
            ->assertSee('review')
            ->assertSee('quick add')
            ->assertDontSee('Edit quick order')
            ->assertDontSee('data-cargo-product-note', false);
    }

    public function test_edit_cargo_does_not_show_quick_or_auto_order_actions(): void
    {
        $this->actingAsAdmin();

        $cargo = Cargo::factory()->create([
            'status' => CargoStatus::Draft,
        ]);

        $html = Livewire::test(EditCargo::class, ['record' => $cargo->getKey()])
            ->assertOk()
            ->assertActionExists('expandOrderCart')
            ->html();

        $this->assertStringNotContainsString('Quick order', $html);
        $this->assertStringNotContainsString('Auto order', $html);
    }

    public function test_list_cargos_header_has_new_quick_and_auto_order_actions(): void
    {
        $this->actingAsAdmin();

        Livewire::test(ListCargos::class)
            ->assertOk()
            ->assertActionExists('create')
            ->assertActionExists('quickOrder')
            ->assertActionExists('autoOrder');
    }

    public function test_quick_order_query_opens_quick_order_modal(): void
    {
        $this->actingAsAdmin();

        Livewire::withQueryParams(['quick_order' => 1])
            ->test(CreateCargo::class)
            ->assertOk()
            ->assertActionMounted('quickOrder')
            ->assertMountedActionModalDontSee('Paste plain text from an email.')
            ->assertMountedActionModalDontSee('Orders are items/rolls (not meters).')
            ->assertMountedActionModalDontSee('Arctic - 50')
            ->assertMountedActionModalDontSee('101 - 2 rit');
    }

    public function test_quick_order_applies_matched_amounts_to_form(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Quick Order Supplier']);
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

        $component = Livewire::test(CreateCargo::class)
            ->fillForm([
                'supplier_id' => $supplier->id,
            ])
            ->callAction('quickOrder', data: [
                'raw_text' => 'AGNONA102ARCTIC30 — 3 vnt',
                'lines' => [
                    [
                        'product_id' => $product->id,
                        'matched' => true,
                        'code' => 'AGNONA102ARCTIC30',
                        'label' => 'Agnona',
                        'amount' => 3,
                        'unit' => 'rolls',
                        'stock' => 570,
                        'size_meters' => 30.0,
                        'detail' => '3 vnt × 30 m = 90 m · stock 570',
                    ],
                ],
            ]);

        $amounts = $component->get('data.cargo_amounts');
        $this->assertSame(3, (int) ($amounts[(string) $product->id] ?? 0));
    }

    public function test_quick_order_draft_is_restored_when_reopened(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Draft Supplier']);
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
        ]);

        $component = Livewire::test(CreateCargo::class)
            ->fillForm([
                'supplier_id' => $supplier->id,
            ])
            ->callAction('quickOrder', data: [
                'raw_text' => "agnona\n102 - 3",
                'lines' => [
                    [
                        'product_id' => $product->id,
                        'matched' => true,
                        'code' => 'AGNONA102ARCTIC30',
                        'label' => 'Agnona · 102 Arctic · 30 m',
                        'amount' => 3,
                        'unit' => 'rolls',
                        'stock' => 0,
                        'size_meters' => 30.0,
                        'detail' => '3 vnt × 30 m = 90 m · stock 0',
                    ],
                ],
            ]);

        $draft = $component->get('quickOrderDraft');
        $this->assertSame("agnona\n102 - 3", $draft['raw_text']);
        $this->assertCount(1, $draft['lines']);
        $this->assertSame(3, (int) ($component->get('data.cargo_amounts')[(string) $product->id] ?? 0));
        $this->assertTrue((bool) $component->get('orderCartOpen'));
        $this->assertCount(1, $component->get('orderCartItems'));

        $component
            ->call('updateOrderCartAmount', $product->id, 5)
            ->assertSet('data.cargo_amounts.'.(string) $product->id, 5)
            ->call('removeOrderCartItem', $product->id)
            ->assertSet('data.cargo_amounts.'.(string) $product->id, 0);
    }

    public function test_product_amount_input_updates_order_cart(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Sync Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '161',
            'color_name' => 'Orange',
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG161-30',
        ]);

        $component = Livewire::test(CreateCargo::class)
            ->fillForm([
                'supplier_id' => $supplier->id,
                'cargo_amounts' => [
                    (string) $product->id => 2,
                ],
            ])
            ->call('onCargoAmountInputUpdated', $product->id, 2);

        $this->assertSame(2, (int) ($component->get('data.cargo_amounts')[(string) $product->id] ?? 0));
        $this->assertCount(1, $component->get('orderCartItems'));
        $this->assertSame(2, $component->get('orderCartItems')[0]['amount']);

        $component
            ->call('updateOrderCartAmount', $product->id, 4)
            ->assertSet('data.cargo_amounts.'.(string) $product->id, 4)
            ->assertDispatched('cargo-amount-synced')
            ->call('updateColorRecommendedStock', $color->id, 900);

        $this->assertSame(900, (int) $color->fresh()->recommended_stock);
    }

    public function test_auto_order_sets_default_amounts_for_low_stock_products(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Auto Order Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);

        $lowColor = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '101',
            'color_name' => 'White',
            'recommended_stock' => 200,
            'default_order' => 15,
        ]);
        $okColor = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '102',
            'color_name' => 'Arctic',
            'recommended_stock' => 200,
            'default_order' => 20,
        ]);

        $lowProduct = Product::factory()->create([
            'color_id' => $lowColor->id,
            'name' => '30',
            'product_code' => 'AG101-30',
            'current_amount' => 3, // 90m < 200m
        ]);
        $okProduct = Product::factory()->create([
            'color_id' => $okColor->id,
            'name' => '30',
            'product_code' => 'AG102-30',
            'current_amount' => 10, // 300m >= 200m
        ]);

        $component = Livewire::test(CreateCargo::class)
            ->fillForm([
                'supplier_id' => $supplier->id,
            ])
            ->call('applyAutoOrder')
            ->assertDispatched('cargo-amounts-batch-synced')
            ->assertSet('orderCartOpen', true);

        $amounts = $component->get('data.cargo_amounts');
        $this->assertGreaterThan(0, (int) ($amounts[(string) $lowProduct->id] ?? 0));
        $this->assertSame(0, (int) ($amounts[(string) $okProduct->id] ?? 0));
        $this->assertSame(
            WarehouseOrderSuggester::DEFAULT_NOTE,
            (string) $component->get('data.comment'),
        );
    }

    public function test_auto_order_shows_unchecked_must_order_lines_that_are_not_auto_checked(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Optional Auto Order Supplier']);
        $checkedCollection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
            'auto_checked_order' => true,
        ]);
        $uncheckedCollection = Collection::factory()->create([
            'name' => 'Paloma',
            'supplier_id' => $supplier->id,
            'auto_checked_order' => false,
        ]);

        $checkedColor = Color::factory()->create([
            'collection_id' => $checkedCollection->id,
            'color_code' => '102',
            'color_name' => 'Arctic',
            'recommended_stock' => 200,
            'default_order' => 10,
            'auto_checked_order' => true,
        ]);
        $uncheckedColor = Color::factory()->create([
            'collection_id' => $uncheckedCollection->id,
            'color_code' => '161',
            'color_name' => 'Orange',
            'recommended_stock' => 200,
            'default_order' => 10,
            'auto_checked_order' => true,
        ]);
        $colorFlagOff = Color::factory()->create([
            'collection_id' => $checkedCollection->id,
            'color_code' => '103',
            'color_name' => 'Beige',
            'recommended_stock' => 200,
            'default_order' => 10,
            'auto_checked_order' => false,
        ]);

        $checkedProduct = Product::factory()->create([
            'color_id' => $checkedColor->id,
            'name' => '30',
            'product_code' => 'AGNONA102ARCTIC',
            'current_amount' => 2,
        ]);
        $uncheckedProduct = Product::factory()->create([
            'color_id' => $uncheckedColor->id,
            'name' => '30',
            'product_code' => 'PALOMA161ORANGE',
            'current_amount' => 2,
        ]);
        $flagOffProduct = Product::factory()->create([
            'color_id' => $colorFlagOff->id,
            'name' => '30',
            'product_code' => 'AGNONA103BEIGE',
            'current_amount' => 2,
        ]);

        $component = Livewire::test(CreateCargo::class)
            ->fillForm([
                'supplier_id' => $supplier->id,
            ])
            ->call('applyAutoOrder')
            ->assertSet('orderCartOpen', true);

        $amounts = $component->get('data.cargo_amounts');
        $this->assertGreaterThan(0, (int) ($amounts[(string) $checkedProduct->id] ?? 0));
        $this->assertSame(0, (int) ($amounts[(string) $uncheckedProduct->id] ?? 0));
        $this->assertSame(0, (int) ($amounts[(string) $flagOffProduct->id] ?? 0));

        $items = collect($component->instance()->orderCartExpandedItems)->keyBy('product_id');
        $this->assertTrue((bool) $items[(int) $checkedProduct->id]['included']);
        $this->assertFalse((bool) $items[(int) $uncheckedProduct->id]['included']);
        $this->assertFalse((bool) $items[(int) $flagOffProduct->id]['included']);
        $this->assertGreaterThan(0, (int) $items[(int) $uncheckedProduct->id]['amount']);
        $this->assertGreaterThan(0, (int) $items[(int) $flagOffProduct->id]['amount']);

        $html = view('filament.admin.components.cargo-order-cart-expanded', [
            'items' => $component->instance()->orderCartExpandedItems,
        ])->render();
        $this->assertStringContainsString((string) $items[(int) $uncheckedProduct->id]['code'], $html);
        $this->assertStringContainsString((string) $items[(int) $flagOffProduct->id]['code'], $html);
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'type="checkbox"'));

        $uncheckedRolls = (int) $items[(int) $uncheckedProduct->id]['amount'];
        $component
            ->call('toggleExpandedCartItem', (int) $uncheckedProduct->id)
            ->assertSet('data.cargo_amounts.'.((string) $uncheckedProduct->id), $uncheckedRolls);

        $this->assertTrue(
            (bool) collect($component->instance()->orderCartExpandedItems)
                ->firstWhere('product_id', (int) $uncheckedProduct->id)['included'],
        );
    }

    public function test_factory_orders_list_stays_open_when_auto_order_qty_is_not_zero(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'List Auto Order Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '104',
            'color_name' => 'Navy',
            'recommended_stock' => 200,
            'default_order' => 12,
        ]);
        Product::factory()->create([
            'color_id' => $color->id,
            'name' => '25',
            'product_code' => 'AGNONA104NAVY25',
            'current_amount' => 1,
        ]);

        Livewire::test(ListCargos::class)
            ->assertOk()
            ->assertNoRedirect()
            ->assertActionExists('autoOrder');
    }

    public function test_factory_orders_list_stays_when_auto_order_qty_is_zero(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'List Covered Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '105',
            'color_name' => 'Grey',
            'recommended_stock' => 200,
            'default_order' => 12,
        ]);
        Product::factory()->create([
            'color_id' => $color->id,
            'name' => '25',
            'product_code' => 'AGNONA105GREY25',
            'current_amount' => 20,
        ]);

        Livewire::test(ListCargos::class)
            ->assertOk()
            ->assertNoRedirect();
    }

    public function test_auto_order_query_prefills_and_opens_expanded_cart(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Menu Auto Order Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '103',
            'color_name' => 'Blanc',
            'recommended_stock' => 200,
            'default_order' => 12,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '25',
            'product_code' => 'AGNONA103BLANC25',
            'current_amount' => 2, // 50m < 200m
        ]);

        Livewire::withQueryParams([
            'auto_order' => 1,
            'supplier_id' => $supplier->id,
        ])
            ->test(CreateCargo::class)
            ->assertOk()
            ->assertSet('orderCartOpen', true)
            ->assertActionMounted('expandOrderCart')
            ->assertSet('data.cargo_amounts.'.((string) $product->id), fn ($qty): bool => (int) $qty > 0)
            ->assertActionExists('saveOrderFromCart')
            ->assertActionEnabled('saveOrderFromCart');
    }

    public function test_expanded_cart_can_add_a_new_product_line(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Add Line Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '120',
            'color_name' => 'Stone',
            'recommended_stock' => 200,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AGNONA120STONE30',
            'current_amount' => 1,
        ]);

        Livewire::test(CreateCargo::class)
            ->fillForm([
                'supplier_id' => $supplier->id,
            ])
            ->call('addExpandedCartProduct', $product->id, 7, 'mark fault visible outside')
            ->assertSet('orderCartOpen', true)
            ->assertSet('data.cargo_amounts.'.((string) $product->id), 7)
            ->assertSet('data.comment', 'mark fault visible outside')
            ->assertDispatched('cargo-amounts-batch-synced');
    }

    public function test_expanded_cart_includes_stock_and_on_order_meters(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Expanded Cart Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Catania',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '1102',
            'color_name' => 'Anthracite',
            'recommended_stock' => 200,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'CATANIA1102AN',
            'current_amount' => 2, // 60m < 200m
        ]);

        $otherCargo = Cargo::query()->create([
            'supplier_id' => $supplier->id,
            'status' => CargoStatus::Ordered,
            'date_shipped' => now()->toDateString(),
            'estimated_arrival' => now()->addWeeks(2)->toDateString(),
        ]);
        CargoItem::query()->create([
            'cargo_id' => $otherCargo->id,
            'product_id' => $product->id,
            'amount' => 7,
            'self_cost' => 0,
        ]);

        $component = Livewire::test(CreateCargo::class)
            ->fillForm([
                'supplier_id' => $supplier->id,
                'cargo_amounts' => [
                    (string) $product->id => 10,
                ],
            ]);

        $items = $component->instance()->orderCartExpandedItems;
        $this->assertCount(1, $items);
        $this->assertSame(60.0, (float) $items[0]['stock_meters']);
        $this->assertSame(60.0, (float) $items[0]['color_stock_meters']);
        // 60 stock + 210 on order covers the 200 m limit → not a must-order highlight
        $this->assertFalse($items[0]['is_low_stock']);
        $this->assertSame(7, (int) $items[0]['on_order_rolls']);
        $this->assertSame(210.0, (float) $items[0]['on_order_meters']);

        $component
            ->call('mountAction', 'expandOrderCart')
            ->assertActionMounted('expandOrderCart');

        $html = view('filament.admin.components.cargo-order-cart-expanded', [
            'items' => $items,
        ])->render();

        $this->assertStringContainsString('CODE', $html);
        $this->assertStringContainsString('DESCRIPTION', $html);
        $this->assertStringContainsString('LIKUTIS M', $html);
        $this->assertStringContainsString('ARRIVING M', $html);
        $this->assertStringNotContainsString('PLAUKIA M', $html);
        $this->assertStringContainsString('QTY (M)', $html);
        $this->assertStringNotContainsString('NOTES', $html);
        $this->assertStringContainsString('300', $html);
        $this->assertStringNotContainsString('Add line', $html);
        $this->assertStringNotContainsString('fi-cargo-cart-expanded__add-btn', $html);
    }

    public function test_expanded_cart_adds_a_line_from_autocomplete_search(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Autocomplete Supplier']);
        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'supplier_id' => $supplier->id,
        ]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '173',
            'color_name' => 'Rose',
            'recommended_stock' => 200,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG173-30',
            'alternative_code' => 'AGNONA173ROSE30',
            'current_amount' => 1,
        ]);

        $component = Livewire::test(CreateCargo::class)
            ->fillForm([
                'supplier_id' => $supplier->id,
            ]);

        $results = $component->instance()->searchExpandedCartProducts('173ROSE');
        $this->assertNotEmpty($results);
        $this->assertSame($product->id, $results[0]['id']);
        $this->assertStringContainsString('AGNONA173ROSE30', $results[0]['label']);

        $component
            ->call('addExpandedCartProductFromSearch', $product->id)
            ->assertSet('data.cargo_amounts.'.((string) $product->id), 1);

        $html = view('filament.admin.components.cargo-order-cart-expanded', [
            'items' => $component->instance()->orderCartExpandedItems,
            'canAddLine' => true,
        ])->render();

        $this->assertStringContainsString('fi-cargo-cart-expanded__add-btn', $html);
        $this->assertStringContainsString('Search code, color, collection…', $html);
        $this->assertStringNotContainsString('Add line', $html);
        $this->assertStringNotContainsString('Use Add line below', $html);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-quick-order@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
