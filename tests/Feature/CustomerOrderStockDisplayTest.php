<?php

namespace Tests\Feature;

use App\Enums\CargoStatus;
use App\Filament\Admin\Resources\Orders\Pages\CreateOrder as AdminCreateOrder;
use App\Filament\Customer\Resources\Orders\Pages\CreateOrder;
use App\Models\Cargo;
use App\Models\CargoItem;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerOrderStockDisplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_catalog_shows_item_counts_and_caps_above_five(): void
    {
        $customer = $this->customer();
        $low = $this->productWithStock('LOW5', 5);
        $high = $this->productWithStock('HIGH12', 12);

        $html = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertOk()
            ->assertSee('fi-cargo-order-wrap--sales fi-cargo-order-wrap--grid', false)
            ->assertSee('fi-cargo-order-wrap--customer', false)
            ->assertSee('data-cargo-order-collections', false)
            ->assertDontSee('Search collections, colors, codes...')
            ->assertSee('data-cargo-order-ordered', false)
            ->assertDontSee('data-cargo-order-view="list"', false)
            ->assertDontSee('data-cargo-order-view="grid"', false)
            ->assertDontSee('fi-cargo-order-view-switch', false)
            ->assertSee('Review order')
            ->assertDontSee('Quick order')
            ->assertDontSee('quick add')
            ->assertDontSee('Save as draft')
            ->assertSee('reserve')
            ->assertSee('clear')
            ->assertSee('data-order-cart-submit', false)
            ->assertSee('data-order-cart-reserve', false)
            ->assertDontSee('Edit quick order')
            ->assertDontSee('data-cargo-order-filter="all"', false)
            ->assertDontSee('Unordered')
            ->assertDontSee('Expand all')
            ->html();

        $this->assertSame(1, preg_match('/<button[^>]*data-order-cart-submit[^>]*>[\s\S]*?<\/button>/', $html, $submitButton));
        $submitButtonText = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($submitButton[0]))));
        $this->assertSame('order', $submitButtonText);
        $this->assertStringContainsString('wire:target="mountAction(\'confirmOrderFromCart\')"', $html);
        $this->assertStringContainsString('wire:target="mountAction(\'reserveFromCart\')"', $html);
        $this->assertStringContainsString('wire:target="clearOrderCart"', $html);
        $this->assertStringContainsString('data-order-amount-input="'.$low->id.'"', $html);
        $this->assertStringContainsString('data-order-amount-input="'.$high->id.'"', $html);
        $this->assertMatchesRegularExpression(
            '/data-order-amount-input="'.$high->id.'"[^>]*max="5"/',
            $html,
        );
        $this->assertStringContainsString('data-order-amount-step="-1"', $html);
        $this->assertStringContainsString('data-order-amount-step="1"', $html);
        $this->assertStringContainsString('fi-cargo-order-amount-stepper', $html);
        $theme = (string) file_get_contents(public_path('css/filament-admin-theme.css'));
        $this->assertStringContainsString('--cargo-order-card-min:13.5rem', $theme);
        $this->assertStringContainsString('calc((100% - 2.8rem) / 6)', $theme);

        $cartHtml = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$low->id, 1)
            ->html();
        $this->assertStringContainsString('data-order-cart-step="-1"', $cartHtml);
        $this->assertStringContainsString('data-order-cart-step="1"', $cartHtml);
        $this->assertStringContainsString('data-order-cart-qty', $cartHtml);
        $this->assertStringContainsString('data-order-cart-label', $html);
        $this->assertDoesNotMatchRegularExpression('/data-order-cart-label="[^"]*€/', $html);
        $this->assertStringContainsString('fi-cargo-order-cart__label">Agnona LOW5 · ', $cartHtml);
        $this->assertStringNotContainsString('fi-cargo-order-cart__label">Agnona LOW5 — ', $cartHtml);
        $this->assertStringContainsString('data-order-cart-code', $html);
        $this->assertStringContainsString('data-order-cart-badge', $html);
        $this->assertStringContainsString('data-order-stock="5"', $html);
        $this->assertStringContainsString('data-order-stock="12"', $html);
        $this->assertMatchesRegularExpression(
            '/fi-cargo-order-stock-label"[^>]*>5<\/div>[\s\S]*?data-order-amount-input="'.$low->id.'"/',
            $html,
        );
        $this->assertMatchesRegularExpression(
            '/fi-cargo-order-stock-label"[^>]*>5\+<\/div>[\s\S]*?data-order-amount-input="'.$high->id.'"/',
            $html,
        );
        $this->assertStringNotContainsString('>stock 5</div>', $html);
        $this->assertStringNotContainsString('>stock 5+</div>', $html);
        $this->assertStringContainsString('Arctic (LOW5)', $html);
        $this->assertStringContainsString('Arctic (HIGH12)', $html);
        $this->assertStringNotContainsString('30m × 12', $html);
        $this->assertStringNotContainsString('360m', $html);
        $this->assertStringNotContainsString('Recommended stock / low-stock benchmark', $html);
        $this->assertStringNotContainsString('Low-stock colors are highlighted', $html);
        $this->assertStringNotContainsString('Choose one collection at the top to browse products.', $html);
        $this->assertStringNotContainsString('fi-cargo-order-row--low-stock', $html);

        $empty = $this->productWithStock('ZERO0', 0);
        $emptyHtml = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertOk()
            ->html();
        $this->assertStringContainsString('fi-cargo-order-row--unavailable', $emptyHtml);
        $this->assertStringContainsString('data-unavailable-title="Out of stock"', $emptyHtml);
        $this->assertMatchesRegularExpression(
            '/data-order-amount-input="'.$empty->id.'"[^>]*disabled/',
            $emptyHtml,
        );
        $this->assertMatchesRegularExpression(
            '/fi-cargo-order-stock-label--empty"[^>]*>Out of stock<\/div>[\s\S]*?data-order-amount-input="'.$empty->id.'"/',
            $emptyHtml,
        );
        $this->assertStringNotContainsString('>stock 0</div>', $emptyHtml);
        $this->assertStringContainsString('AGNONALOW530', $html);
        $this->assertStringContainsString('AGNONAHIGH1230', $html);
        $this->assertStringNotContainsString('fi-cargo-order-size', $html);
        $this->assertStringNotContainsString('>30 m<', $html);
        $this->assertStringContainsString('fi-cargo-order-collection-name">Agnona LOW5</span>', $html);
        $this->assertStringContainsString('fi-cargo-order-collection-name">Agnona HIGH12</span>', $html);
        $this->assertDoesNotMatchRegularExpression('/fi-cargo-order-collection-name">Agnona (LOW5|HIGH12) — /', $html);
    }

    public function test_customer_catalog_hides_unavailable_sibling_roll_size(): void
    {
        $customer = $this->customer();
        $onlyThirty = $this->colorWithRollSizes('PAIR30', 0, 4);
        $onlyTwentyFive = $this->colorWithRollSizes('PAIR25', 3, 0);
        $bothEmpty = $this->colorWithRollSizes('PAIR00', 0, 0);
        $bothStocked = $this->colorWithRollSizes('PAIR99', 2, 5);

        $html = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertOk()
            ->html();

        $this->assertStringNotContainsString('data-order-amount-input="'.$onlyThirty['25']->id.'"', $html);
        $this->assertStringContainsString('data-order-amount-input="'.$onlyThirty['30']->id.'"', $html);

        $this->assertStringContainsString('data-order-amount-input="'.$onlyTwentyFive['25']->id.'"', $html);
        $this->assertStringNotContainsString('data-order-amount-input="'.$onlyTwentyFive['30']->id.'"', $html);

        $this->assertStringNotContainsString('data-order-amount-input="'.$bothEmpty['25']->id.'"', $html);
        $this->assertStringContainsString('data-order-amount-input="'.$bothEmpty['30']->id.'"', $html);
        $this->assertMatchesRegularExpression(
            '/data-unavailable-title="Out of stock"[\s\S]*?data-order-amount-input="'.$bothEmpty['30']->id.'"/',
            $html,
        );

        $this->assertStringContainsString('data-order-amount-input="'.$bothStocked['25']->id.'"', $html);
        $this->assertStringContainsString('data-order-amount-input="'.$bothStocked['30']->id.'"', $html);
    }

    public function test_admin_catalog_still_shows_meter_stock_formula(): void
    {
        $this->admin();
        $product = $this->productWithStock('ADMIN12', 12);

        $html = Livewire::test(AdminCreateOrder::class)
            ->assertOk()
            ->html();

        $this->assertStringContainsString('data-order-amount-input="'.$product->id.'"', $html);
        $this->assertStringContainsString('30m × 12 = ', $html);
        $this->assertStringContainsString('360m', $html);
        $this->assertStringContainsString('Recommended stock / low-stock benchmark (read-only)', $html);
        $this->assertStringNotContainsString('Low-stock colors are highlighted', $html);
        $this->assertStringNotContainsString('Choose one collection at the top to browse products.', $html);
        $this->assertStringContainsString('fi-cargo-order-row--low-stock', $html);
        $this->assertStringNotContainsString('fi-cargo-order-meta-formula">5+</span>', $html);
        $this->assertStringContainsString('AGNONAADMIN1230', $html);
        $this->assertStringContainsString('Arctic (ADMIN12)', $html);
        $this->assertMatchesRegularExpression('/fi-cargo-order-collection-name">Agnona ADMIN12 — /', $html);
        $this->assertMatchesRegularExpression('/data-order-cart-label="Agnona ADMIN12 — [^"]*€/', $html);
        $this->assertStringNotContainsString('fi-cargo-order-size', $html);
        $this->assertStringNotContainsString('>30 m<', $html);
        $this->assertStringNotContainsString('stock 5+', $html);
    }

    public function test_customer_upcoming_amount_is_capped_above_five(): void
    {
        $customer = $this->customer();
        $product = $this->productWithStock('EST12', 2);

        $cargo = Cargo::factory()->create([
            'status' => CargoStatus::Shipped,
            'estimated_arrival' => '2026-10-22',
        ]);
        CargoItem::factory()->create([
            'cargo_id' => $cargo->id,
            'product_id' => $product->id,
            'amount' => 12,
        ]);

        $html = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertOk()
            ->html();

        $this->assertStringContainsString('OCT22 5+', $html);
        $this->assertStringNotContainsString('OCT22 12', $html);
        $this->assertStringNotContainsString('Est.', $html);
        $this->assertStringNotContainsString('5+ · Est. OCT22', $html);

        $held = $this->productWithStock('HELD0', 0);
        $heldCargo = Cargo::factory()->create([
            'status' => CargoStatus::Shipped,
            'estimated_arrival' => '2026-11-17',
        ]);
        CargoItem::factory()->create([
            'cargo_id' => $heldCargo->id,
            'product_id' => $held->id,
            'amount' => 4,
        ]);
        app(\App\Services\ReservationService::class)->createForUser($customer, [$held->id => 4]);

        $heldHtml = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertOk()
            ->html();
        $this->assertStringContainsString('data-unavailable-title="Out of stock · NOV17"', $heldHtml);
        $this->assertStringContainsString('data-order-est="NOV17"', $heldHtml);
        $this->assertStringContainsString('Out of stock', $heldHtml);

        $cartHtml = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 2)
            ->html();
        $this->assertMatchesRegularExpression('/data-order-cart-badge[^>]*>2 \(1\)</', $cartHtml);
    }

    public function test_customer_catalog_shows_out_of_stock_and_arrival_when_only_incoming(): void
    {
        $customer = $this->customer();
        $product = $this->productWithStock('ONLYIN', 0);

        $cargo = Cargo::factory()->create([
            'status' => CargoStatus::Shipped,
            'estimated_arrival' => '2026-09-21',
        ]);
        CargoItem::factory()->create([
            'cargo_id' => $cargo->id,
            'product_id' => $product->id,
            'amount' => 4,
        ]);

        $html = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertOk()
            ->html();

        $this->assertMatchesRegularExpression(
            '/fi-cargo-order-stock-label--empty"[^>]*>Out of stock<\/div>[\s\S]*?data-order-amount-input="'.$product->id.'"/',
            $html,
        );
        $this->assertStringContainsString('SEP21 4', $html);
        $this->assertStringNotContainsString('Est.', $html);
        $this->assertStringContainsString('data-order-est="SEP21"', $html);
        $this->assertDoesNotMatchRegularExpression(
            '/fi-cargo-order-row--unavailable[\s\S]*?data-order-amount-input="'.$product->id.'"/',
            $html,
        );
    }

    public function test_customer_expanded_cart_shows_capped_item_stock(): void
    {
        $customer = $this->customer();
        $product = $this->productWithStock('CART12', 12);

        $component = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 1);

        $items = $component->instance()->orderCartExpandedItems;
        $this->assertSame(12, (int) $items[0]['stock']);
        $this->assertSame('1 item(s) · 1 pallet on this order', $component->instance()->orderCartModalDescription());

        $component
            ->call('mountAction', 'expandOrderCart')
            ->assertActionMounted('expandOrderCart')
            ->assertMountedActionModalSee('1 item(s) · 1 pallet on this order');

        $html = view('filament.admin.components.cargo-order-cart-expanded', [
            'items' => $items,
            'customerStock' => true,
            'canAddLine' => true,
            'addLineField' => true,
        ])->render();

        $this->assertStringContainsString('STOCK', $html);
        $this->assertStringContainsString('ARRIVING', $html);
        $this->assertStringNotContainsString('ARRIVING M', $html);
        $this->assertStringContainsString('>QTY</th>', $html);
        $this->assertStringNotContainsString('QTY (M)', $html);
        $this->assertStringNotContainsString('PLAUKIA', $html);
        $this->assertStringContainsString('>5+</span>', $html);
        $this->assertStringContainsString('updateExpandedCartAmount('.$product->id, $html);
        $this->assertStringNotContainsString('updateExpandedCartMeters(', $html);
        $this->assertMatchesRegularExpression('/fi-cargo-cart-expanded__qty-input"[^>]*value="1"/', $html);
        $this->assertStringNotContainsString('LIKUTIS M', $html);
        $this->assertStringNotContainsString('360', $html);
        $this->assertStringNotContainsString('value="30"', $html);
        $this->assertStringNotContainsString('is-low-stock', $html);
        $this->assertStringNotContainsString('fi-cargo-cart-expanded__add-btn', $html);
        $this->assertStringContainsString('fi-cargo-cart-expanded__add--field', $html);
        $this->assertStringContainsString('Add product', $html);
        $this->assertStringNotContainsString('Add line', $html);
    }

    public function test_customer_expanded_cart_can_add_a_product_from_autocomplete(): void
    {
        $customer = $this->customer();
        $inCart = $this->productWithStock('CARTADD', 8);
        $extra = $this->productWithStock('EXTRAADD', 6);
        $empty = $this->productWithStock('ZEROADD', 0);

        $component = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$inCart->id, 1);

        $results = $component->instance()->searchExpandedCartProducts('EXTRAADD');
        $this->assertNotEmpty($results);
        $this->assertSame($extra->id, $results[0]['id']);
        $this->assertStringContainsString('AGNONAEXTRAADD30', $results[0]['label']);

        $missing = $component->instance()->searchExpandedCartProducts('ZEROADD');
        $this->assertSame([], $missing);

        $component
            ->call('addExpandedCartProductFromSearch', $extra->id)
            ->assertSet('data.order_amounts.'.((string) $extra->id), 1)
            ->assertSet('data.order_amounts.'.((string) $inCart->id), 1);

        $component
            ->call('addExpandedCartProductFromSearch', $empty->id)
            ->assertSet('data.order_amounts.'.((string) $empty->id), 0);

        $component
            ->call('mountAction', 'expandOrderCart')
            ->assertActionMounted('expandOrderCart')
            ->assertMountedActionModalSee('Add product')
            ->assertMountedActionModalSee('AGNONAEXTRAADD30');
    }

    /**
     * @return array{25: Product, 30: Product}
     */
    private function colorWithRollSizes(string $code, int $rolls25, int $rolls30): array
    {
        $collection = Collection::factory()->create(['name' => 'Agnona '.$code]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => $code,
            'color_name' => 'White',
            'recommended_stock' => 1000,
        ]);

        return [
            25 => Product::factory()->create([
                'color_id' => $color->id,
                'name' => '25',
                'product_code' => $code.'25',
                'alternative_code' => 'AGNONA'.$code.'25',
                'current_amount' => $rolls25,
            ]),
            30 => Product::factory()->create([
                'color_id' => $color->id,
                'name' => '30',
                'product_code' => $code.'30',
                'alternative_code' => 'AGNONA'.$code.'30',
                'current_amount' => $rolls30,
            ]),
        ];
    }

    private function productWithStock(string $code, int $rolls): Product
    {
        $collection = Collection::factory()->create(['name' => 'Agnona '.$code]);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => $code,
            'color_name' => 'Arctic',
            'recommended_stock' => 1000,
        ]);

        return Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => $code,
            'alternative_code' => 'AGNONA'.$code.'30',
            'current_amount' => $rolls,
        ]);
    }

    private function customer(): User
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);
        Filament::setCurrentPanel(Filament::getPanel('customer'));

        return $customer;
    }

    private function admin(): User
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['email' => 'admin-stock-display@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
