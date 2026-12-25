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
            ->assertSee('data-cargo-order-collections', false)
            ->assertDontSee('Search collections, colors, codes...')
            ->assertSee('data-cargo-order-ordered', false)
            ->assertDontSee('data-cargo-order-filter="all"', false)
            ->assertDontSee('Unordered')
            ->assertDontSee('Expand all')
            ->html();

        $this->assertStringContainsString('data-order-amount-input="'.$low->id.'"', $html);
        $this->assertStringContainsString('data-order-amount-input="'.$high->id.'"', $html);
        $this->assertStringContainsString('data-order-amount-step="-1"', $html);
        $this->assertStringContainsString('data-order-amount-step="1"', $html);
        $this->assertStringContainsString('fi-cargo-order-amount-stepper', $html);
        $this->assertStringContainsString('data-order-cart-label', $html);
        $this->assertStringContainsString('data-order-cart-code', $html);
        $this->assertStringContainsString('data-order-cart-badge', $html);
        $this->assertStringContainsString('data-order-stock="5"', $html);
        $this->assertStringContainsString('data-order-stock="12"', $html);
        $this->assertMatchesRegularExpression(
            '/fi-cargo-order-stock-label"[^>]*>stock 5<\/div>[\s\S]*?data-order-amount-input="'.$low->id.'"/',
            $html,
        );
        $this->assertMatchesRegularExpression(
            '/fi-cargo-order-stock-label"[^>]*>stock 5\+<\/div>[\s\S]*?data-order-amount-input="'.$high->id.'"/',
            $html,
        );
        $this->assertStringContainsString('Arctic (LOW5)', $html);
        $this->assertStringContainsString('Arctic (HIGH12)', $html);
        $this->assertStringNotContainsString('30m × 12', $html);
        $this->assertStringNotContainsString('360m', $html);
        $this->assertStringNotContainsString('Recommended stock / low-stock benchmark', $html);
        $this->assertStringNotContainsString('Low-stock colors are highlighted', $html);
        $this->assertStringNotContainsString('fi-cargo-order-row--low-stock', $html);

        $empty = $this->productWithStock('ZERO0', 0);
        $emptyHtml = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertOk()
            ->html();
        $this->assertStringContainsString('fi-cargo-order-row--unavailable', $emptyHtml);
        $this->assertMatchesRegularExpression(
            '/data-order-amount-input="'.$empty->id.'"[^>]*disabled/',
            $emptyHtml,
        );
        $this->assertStringContainsString('stock 0', $emptyHtml);
        $this->assertStringContainsString('AGNONALOW530', $html);
        $this->assertStringContainsString('AGNONAHIGH1230', $html);
        $this->assertStringNotContainsString('fi-cargo-order-size', $html);
        $this->assertStringNotContainsString('>30 m<', $html);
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
        $this->assertStringContainsString('Low-stock colors are highlighted', $html);
        $this->assertStringContainsString('fi-cargo-order-row--low-stock', $html);
        $this->assertStringNotContainsString('fi-cargo-order-meta-formula">5+</span>', $html);
        $this->assertStringContainsString('AGNONAADMIN1230', $html);
        $this->assertStringContainsString('Arctic (ADMIN12)', $html);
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

        $this->assertStringContainsString('5+ · Est. 10-22', $html);
        $this->assertStringNotContainsString('12 · Est. 10-22', $html);
        $this->assertStringNotContainsString('Est. 2026-10-22', $html);

        $cartHtml = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 2)
            ->html();
        $this->assertMatchesRegularExpression('/data-order-cart-badge[^>]*>2 · 1</', $cartHtml);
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
        $this->assertStringNotContainsString('Add line', $html);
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
