<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Orders\Pages\CreateOrder;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderQuickOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_order_has_quick_order_and_cart_but_not_auto_order(): void
    {
        $this->actingAsAdmin();

        Livewire::test(CreateOrder::class)
            ->assertOk()
            ->assertActionExists('quickOrder')
            ->assertActionExists('expandOrderCart')
            ->assertActionDoesNotExist('autoOrder')
            ->assertDontSee('Auto order')
            ->assertSee('Save as draft')
            ->mountAction('quickOrder')
            ->assertMountedActionModalDontSee('Paste plain text from an email.')
            ->assertMountedActionModalDontSee('Orders are items/rolls (not meters).')
            ->assertMountedActionModalDontSee('Arctic - 50')
            ->assertMountedActionModalDontSee('101 - 2 rit')
            ->assertMountedActionModalSee('Comment')
            ->assertMountedActionModalDontSee('Confirm order')
            ->assertMountedActionModalSee('Reserve');
    }

    public function test_create_order_product_picker_defaults_to_grid_view(): void
    {
        $this->actingAsAdmin();

        Livewire::test(CreateOrder::class)
            ->assertOk()
            ->assertSee('Comment')
            ->assertSee('fi-cargo-order-wrap--sales fi-cargo-order-wrap--grid', false)
            ->assertSee('data-cargo-order-head aria-hidden="true" hidden', false)
            ->assertSee('data-cargo-order-collections', false)
            ->assertDontSee('Search collections, colors, codes...')
            ->assertDontSee('data-cargo-order-search', false)
            ->assertSee('data-cargo-order-ordered', false)
            ->assertSee('data-cargo-order-view="list"', false)
            ->assertSee('data-cargo-order-view="grid"', false)
            ->assertSee('Review order')
            ->assertSee('quick add')
            ->assertDontSee('data-order-cart-submit', false)
            ->assertSee('data-order-cart-reserve', false)
            ->assertSee('Reserve')
            ->assertDontSee('Edit quick order')
            ->assertDontSee('data-cargo-order-filter="all"', false)
            ->assertDontSee('data-cargo-order-filter="unordered"', false)
            ->assertDontSee('Unordered')
            ->assertDontSee('Expand all')
            ->assertDontSee('Collapse all')
            ->assertDontSee('data-order-note-input', false);

        $script = (string) file_get_contents(public_path('js/cargo-order-picker.js'));
        $this->assertStringContainsString("view: 'grid'", $script);
        $this->assertStringNotContainsString("view: 'list'", $script);
        $this->assertStringContainsString('fi-cargo-order-wrap--customer', $script);
        $this->assertStringContainsString('data-cargo-order-collection', $script);
        $this->assertStringContainsString('data-order-amount-step', $script);
        $this->assertStringContainsString('Out of stock · Est.', $script);
        $this->assertStringContainsString('Out of stock · ${est}', $script);
        $this->assertStringContainsString("mountAction('expandOrderCart')", $script);
        $this->assertStringContainsString('alignOrderToolbarWithHeader', $script);
        $this->assertStringContainsString('flushPendingOrderAmounts', $script);
        $this->assertStringNotContainsString("Livewire.hook('commit'", $script);
        $this->assertStringNotContainsString('fi-cargo-order-collapsed', $script);

        $theme = (string) file_get_contents(public_path('css/filament-admin-theme.css'));
        $this->assertStringContainsString('--cargo-order-card-min:10.875rem', $theme);
        $this->assertStringContainsString('repeat(auto-fill, minmax(min(100%, max(var(--cargo-order-card-min)', $theme);
    }

    public function test_quick_order_applies_matched_amounts_to_order_form(): void
    {
        $this->actingAsAdmin();

        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create([
            'company_name' => 'Test Customer UAB',
            'name' => 'Jonas',
            'surname' => 'Jonaitis',
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '102',
            'color_name' => 'Arctic',
            'recommended_stock' => 500,
        ]);
        $product = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG102ARCTIC-30',
            'alternative_code' => 'AGNONA102ARCTIC30',
            'current_amount' => 2,
        ]);

        Livewire::test(CreateOrder::class)
            ->callAction('quickOrder', data: [
                'user_id' => $customer->id,
                'raw_text' => 'AGNONA102ARCTIC30 — 4',
                'lines' => [
                    [
                        'product_id' => $product->id,
                        'code' => 'AGNONA102ARCTIC30',
                        'label' => 'Agnona · 102 Arctic',
                        'amount' => 4,
                        'unit' => 'rolls',
                        'matched' => true,
                        'stock' => 2,
                        'size_meters' => 30.0,
                        'detail' => '',
                    ],
                ],
                'summary' => 'Užsakymas:',
            ])
            ->assertSet('data.user_id', $customer->id)
            ->assertSet('data.order_amounts.'.$product->id, 4)
            ->assertSet('orderCartOpen', true);
    }

    public function test_order_product_row_marks_low_stock_read_only_recommended(): void
    {
        $this->actingAsAdmin();

        $collection = Collection::factory()->create(['name' => 'Borga']);
        Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '121',
            'color_name' => 'Black',
            'recommended_stock' => 1000,
        ]);
        Product::factory()->create([
            'color_id' => Color::query()->where('color_code', '121')->value('id'),
            'name' => '30',
            'current_amount' => 1,
        ]);

        $html = Livewire::test(CreateOrder::class)->html();

        $this->assertStringContainsString('fi-cargo-order-row--low-stock', $html);
        $this->assertStringContainsString('fi-cargo-order-rec-btn is-disabled', $html);
        $this->assertStringContainsString('Recommended stock / low-stock benchmark (read-only)', $html);
        $this->assertStringNotContainsString('data-recommended-stock="1" class="fi-cargo-order-rec-btn"', $html);
    }

    public function test_order_row_low_stock_uses_color_total_not_each_size_sku(): void
    {
        $this->actingAsAdmin();

        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '103',
            'color_name' => 'Blanc',
            'recommended_stock' => 200,
        ]);
        Product::factory()->create([
            'color_id' => $color->id,
            'name' => '30',
            'product_code' => 'AG103-30',
            'current_amount' => 7, // 210 m — above recommended
        ]);
        $emptyPartial = Product::factory()->create([
            'color_id' => $color->id,
            'name' => '25',
            'product_code' => 'AG103-25',
            'current_amount' => 0,
        ]);

        $html = Livewire::test(CreateOrder::class)->html();

        $this->assertStringNotContainsString('data-order-amount-input="'.$emptyPartial->id.'"', $html);
        $this->assertTrue(
            (bool) preg_match(
                '/class="([^"]*fi-cargo-order-row[^"]*)"[^>]*data-stock-meters="([^"]*)"[^>]*>[\s\S]*?data-order-amount-input="'.$color->products()->where('name', '30')->value('id').'"/',
                $html,
                $match,
            ),
            'AG103-30 catalog row not found',
        );

        $this->assertStringNotContainsString(
            'fi-cargo-order-row--low-stock',
            $match[1],
            'In-stock 30 m row should not be low-stock when color total meters meet recommended',
        );
        $this->assertSame('210', $match[2], 'data-stock-meters should be the color total');
    }

    public function test_amount_input_updates_cart_without_auto_order(): void
    {
        $this->actingAsAdmin();

        $product = Product::factory()->create(['current_amount' => 10]);

        Livewire::test(CreateOrder::class)
            ->call('onOrderAmountInputUpdated', $product->id, 3)
            ->assertSet('data.order_amounts.'.$product->id, 3)
            ->assertSet('orderCartOpen', true)
            ->assertDispatched('order-amount-synced');
    }

    public function test_toggle_order_cart_updates_open_state(): void
    {
        $this->actingAsAdmin();

        Livewire::test(CreateOrder::class)
            ->assertSet('orderCartOpen', false)
            ->call('toggleOrderCart')
            ->assertSet('orderCartOpen', true)
            ->call('toggleOrderCart')
            ->assertSet('orderCartOpen', false);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');

        $admin = User::factory()->create(['email' => 'admin-order-quick@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
