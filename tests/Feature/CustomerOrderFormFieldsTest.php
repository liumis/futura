<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Orders\Pages\CreateOrder as AdminCreateOrder;
use App\Filament\Customer\Resources\Orders\Pages\CreateOrder;
use App\Filament\Customer\Resources\Orders\Pages\EditOrder;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Order;
use App\Models\Package;
use App\Models\Product;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerOrderFormFieldsTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_create_hides_shipping_order_number_and_date_but_stores_today(): void
    {
        $customer = $this->customer();

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertFormFieldIsHidden('user_id')
            ->assertFormFieldIsHidden('shipping_cost')
            ->assertFormFieldIsHidden('customer_order_number')
            ->assertFormFieldIsHidden('order_date')
            ->assertFormFieldIsHidden('warehouse_comment')
            ->assertDontSee('Optional while drafting — required when you add lines to the order.')
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->first();
        $this->assertNotNull($order);
        $this->assertSame(now()->toDateString(), $order->order_date?->toDateString());
        $this->assertSame(0.0, (float) $order->shipping_cost);
        $this->assertNull($order->customer_order_number);
    }

    public function test_customer_sees_calculated_shipping_and_order_number_as_readonly_and_save_keeps_them(): void
    {
        $customer = $this->customer();
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Draft,
            'shipping_cost' => 18.5,
            'customer_order_number' => 'PO-100',
            'order_date' => '2026-01-03',
            'pallet_count' => 3,
        ]);

        Livewire::actingAs($customer)
            ->test(EditOrder::class, ['record' => $order->getKey()])
            ->assertFormFieldIsVisible('shipping_cost')
            ->assertFormFieldIsReadOnly('shipping_cost')
            ->assertFormFieldIsVisible('customer_order_number')
            ->assertFormFieldIsReadOnly('customer_order_number')
            ->assertFormFieldIsHidden('order_date')
            ->assertFormFieldIsHidden('warehouse_comment')
            ->call('save')
            ->assertHasNoFormErrors();

        $order->refresh();
        $this->assertSame(18.5, (float) $order->shipping_cost);
        $this->assertSame('PO-100', $order->customer_order_number);
        $this->assertSame('2026-01-03', $order->order_date?->toDateString());
        $this->assertSame(3, $order->pallet_count);
    }

    public function test_customer_package_summary_is_compact_and_read_only(): void
    {
        $this->packageProfile();
        $customer = $this->customer();

        $component = Livewire::actingAs($customer)
            ->test(CreateOrder::class);

        $html = $component->html();

        $this->assertStringContainsString('Number of packages', $html);
        $this->assertStringContainsString('Number of pallets', $html);
        $this->assertStringContainsString('Reserve', $html);
        $this->assertStringNotContainsString('Total package weight', $html);
        $this->assertStringNotContainsString('Wood (palletes)', $html);
        $this->assertStringNotContainsString('Recalculate', $html);
        $this->assertStringNotContainsString('Pallet count', $html);

        $submitAction = TestAction::make('create')->schemaComponent('content.form-actions', schema: '');

        $component
            ->mountAction($submitAction)
            ->assertActionMounted($submitAction)
            ->assertMountedActionModalSee('Number of packages')
            ->assertMountedActionModalSee('Number of pallets')
            ->assertMountedActionModalSee('Reserve')
            ->assertMountedActionModalSee('Comment')
            ->assertMountedActionModalDontSee('Total package weight')
            ->callAction($submitAction, data: [
                'warehouse_comment' => 'Please call before delivery.',
            ])
            ->assertHasNoFormErrors();

        $order = Order::query()->first();
        $this->assertNotNull($order);
        $this->assertSame('Please call before delivery.', $order->warehouse_comment);
        $this->assertSame(OrderStatus::Pending, $order->status);
    }

    public function test_customer_draft_submit_shows_package_counts_and_comment(): void
    {
        $this->packageProfile();
        $customer = $this->customer();
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Draft,
            'warehouse_comment' => 'saved on draft',
        ]);

        Livewire::actingAs($customer)
            ->test(EditOrder::class, ['record' => $order->getKey()])
            ->assertFormFieldIsHidden('warehouse_comment')
            ->mountAction('submitOrder')
            ->assertActionMounted('submitOrder')
            ->assertMountedActionModalSee('Number of packages')
            ->assertMountedActionModalSee('Number of pallets')
            ->assertMountedActionModalSee('Reserve')
            ->assertMountedActionModalSee('Comment')
            ->unmountAction()
            ->callAction('submitOrder', data: [
                'warehouse_comment' => 'from draft submit',
            ])
            ->assertHasNoFormErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame('from draft submit', $order->warehouse_comment);
    }

    public function test_admin_package_summary_stays_editable(): void
    {
        $this->packageProfile();
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $html = Livewire::actingAs($admin)
            ->test(AdminCreateOrder::class)
            ->html();

        $this->assertStringContainsString('Recalculate', $html);
        $this->assertStringContainsString('Pallet count', $html);
        $this->assertStringNotContainsString('max-w-xl', $html);
    }

    public function test_customer_quick_order_hides_customer_select_and_adds_lines_for_self(): void
    {
        $customer = $this->customer();
        $collection = Collection::factory()->create(['name' => 'Agnona']);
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
            'current_amount' => 4,
        ]);

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->mountAction('quickOrder')
            ->assertMountedActionModalDontSee('Optional while drafting — required when you add lines to the order.')
            ->assertMountedActionModalDontSee('Select an option')
            ->assertMountedActionModalDontSee('Paste plain text from an email.')
            ->assertMountedActionModalDontSee('Orders are items/rolls (not meters).')
            ->assertMountedActionModalDontSee('Arctic - 50')
            ->assertMountedActionModalDontSee('101 - 2 rit')
            ->assertMountedActionModalSee('Comment')
            ->assertMountedActionModalSee('Confirm order')
            ->assertMountedActionModalSee('Reserve')
            ->unmountAction()
            ->callAction('quickOrder', data: [
                'raw_text' => 'AGNONA102ARCTIC30 — 2',
                'lines' => [
                    [
                        'product_id' => $product->id,
                        'code' => 'AGNONA102ARCTIC30',
                        'label' => 'Agnona · 102 Arctic',
                        'amount' => 2,
                        'unit' => 'rolls',
                        'matched' => true,
                        'stock' => 4,
                        'size_meters' => 30.0,
                        'detail' => '',
                    ],
                ],
                'summary' => 'Užsakymas:',
            ])
            ->assertSet('data.order_amounts.'.$product->id, 2)
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->first();
        $this->assertNotNull($order);
        $this->assertSame($customer->id, $order->user_id);
    }

    public function test_admin_create_still_shows_shipping_order_number_and_date(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(AdminCreateOrder::class)
            ->assertFormFieldIsVisible('shipping_cost')
            ->assertFormFieldIsVisible('customer_order_number')
            ->assertFormFieldIsVisible('order_date');
    }

    private function customer(): User
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);
        Filament::setCurrentPanel(Filament::getPanel('customer'));

        return $customer;
    }

    private function packageProfile(): void
    {
        Package::query()->create([
            'name' => 'Standard',
            'total_weight' => 1,
            'plastic_weight' => 0.1,
            'cardboard_i_weight' => 0.1,
            'cardboard_ii_weight' => 0.1,
            'items_on_palette' => 20,
            'palette_weight' => 15,
        ]);
    }
}
