<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Customer\Resources\Orders\OrderResource;
use App\Filament\Customer\Resources\Orders\Pages\EditOrder;
use App\Filament\Customer\Resources\Orders\Pages\ListOrders;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Package;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerOrderListTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_order_list_shows_item_and_pallet_counts(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create();
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Pending,
            'pallet_count' => null,
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => 2,
        ]);

        $order->load('orderItems');

        Livewire::actingAs($customer)
            ->test(ListOrders::class)
            ->assertSee('Items')
            ->assertSee('Pallets');

        $this->assertSame(2, $order->itemCount());
        $this->assertSame(1, $order->palletCount());
    }

    public function test_customer_edit_opens_the_order_cart_and_can_save_a_pending_order(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 10]);
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Pending,
            'submitted_at' => now(),
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => 2,
        ]);

        Livewire::actingAs($customer)
            ->test(ListOrders::class)
            ->assertSee('Edit')
            ->assertTableActionHasUrl('edit', OrderResource::getUrl('edit', ['record' => $order]));

        Livewire::actingAs($customer)
            ->test(EditOrder::class, ['record' => $order->getKey()])
            ->assertSee('fi-customer-order-quick-cart-boot', false)
            ->mountAction('expandOrderCart')
            ->assertActionMounted('expandOrderCart')
            ->assertSee('Order cart')
            ->unmountAction()
            ->assertRedirect(OrderResource::getUrl('index'));

        Livewire::actingAs($customer)
            ->test(EditOrder::class, ['record' => $order->getKey()])
            ->mountAction('expandOrderCart')
            ->assertActionMounted('expandOrderCart')
            ->assertSee('Order cart')
            ->set('data.order_amounts.'.((string) $product->id), 3)
            ->call('savePendingOrderFromCart')
            ->assertHasNoErrors();

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        $this->assertSame(3, (int) $order->fresh()->orderItems()->where('product_id', $product->id)->value('amount'));
    }

    public function test_customer_order_list_shows_pending_edit_time_left_and_auto_confirm_time(): void
    {
        Carbon::setTestNow('2026-12-26 16:00:00');

        $customer = $this->customer();
        $pending = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Pending,
            'submitted_at' => '2026-12-26 15:24:56',
        ]);
        $completed = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed,
            'submitted_at' => '2026-12-20 10:00:00',
        ]);

        $this->assertSame('1 h 24 min', $pending->pendingEditTimeLeftLabel());
        $this->assertSame('2026-12-26 19:24', $pending->pendingAutoConfirmAtLabel());
        $this->assertSame('—', $completed->pendingEditTimeLeftLabel());
        $this->assertSame('—', $completed->pendingAutoConfirmAtLabel());

        Livewire::actingAs($customer)
            ->test(ListOrders::class)
            ->assertSee('Time left')
            ->assertSee('Auto confirmed')
            ->assertSee('Details')
            ->assertDontSee('Quick view')
            ->assertSee('1 h 24 min')
            ->assertSee('2026-12-26 19:24')
            ->assertCanSeeTableRecords([$pending, $completed]);

        Carbon::setTestNow();
    }

    public function test_customer_order_details_hide_package_profile(): void
    {
        $customer = $this->customer();
        $package = Package::query()->create([
            'name' => 'MAYUR UNIQUOTERS LTD DEFAULT',
            'items_on_palette' => 20,
        ]);
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed,
            'package_id' => $package->id,
        ]);

        $html = view('filament.admin.components.order-items-quick-view', [
            'order' => $order->loadMissing(['orderItems.product.color.collection', 'user', 'package']),
        ])->render();

        $this->assertStringNotContainsString('MAYUR UNIQUOTERS LTD DEFAULT', $html);
        $this->assertStringNotContainsString('>Package</p>', $html);

        Livewire::actingAs($customer)
            ->test(ListOrders::class)
            ->mountTableAction('quick_view', $order)
            ->assertMountedActionModalSee('Order #'.$order->id.' items')
            ->assertMountedActionModalSee('Pallets')
            ->assertMountedActionModalDontSee('MAYUR UNIQUOTERS LTD DEFAULT')
            ->assertMountedActionModalDontSee('>Package</p>', false);
    }

    public function test_customer_filters_orders_by_date_and_status(): void
    {
        $customer = $this->customer();
        $agnona = Product::factory()->create(['product_code' => 'AGN-20']);
        $paloma = Product::factory()->create(['product_code' => 'PAL-20']);

        $january = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Shipped,
            'order_date' => '2026-01-10',
        ]);
        OrderItem::factory()->create([
            'order_id' => $january->id,
            'product_id' => $agnona->id,
            'amount' => 2,
        ]);

        $march = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Pending,
            'order_date' => '2026-03-15',
        ]);
        OrderItem::factory()->create([
            'order_id' => $march->id,
            'product_id' => $paloma->id,
            'amount' => 1,
        ]);

        $list = Livewire::actingAs($customer)
            ->test(ListOrders::class)
            ->assertSee('Date')
            ->assertSee('Status')
            ->assertTableFilterExists('order_date')
            ->assertTableFilterExists('status')
            ->assertCanSeeTableRecords([$january, $march])
            ->filterTable('status', OrderStatus::Shipped->value)
            ->assertCanSeeTableRecords([$january])
            ->assertCanNotSeeTableRecords([$march])
            ->filterTable('status', null)
            ->filterTable('order_date', [
                'from' => '2026-03-01',
                'until' => '2026-03-31',
            ])
            ->assertCanSeeTableRecords([$march])
            ->assertCanNotSeeTableRecords([$january]);

        $this->assertNull($list->instance()->getTable()->getFilter('product'));
        $this->assertStringNotContainsString('tableFilters.product', $list->html());
    }

    public function test_customer_downloads_a_generated_invoice_without_sharepoint(): void
    {
        $customer = $this->customer();
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed,
            'order_date' => '2026-12-01',
        ]);
        $withoutInvoice = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Draft,
        ]);

        Invoice::query()->create([
            'order_id' => $order->id,
            'invoice_number' => 'FTE-9001',
            'invoice_date' => '2026-12-02',
            'upload_date' => '2026-12-02',
            'uploaded_by' => $customer->id,
            'sum_without_vat' => 100,
            'vat' => 21,
            'sum_inc_vat' => 121,
            'paid_amount' => 0,
            'paid' => false,
            'sharepoint_web_url' => 'https://futuratextiles.sharepoint.com/sites/dvs/invoice.pdf',
        ]);

        Livewire::actingAs($customer)
            ->test(ListOrders::class)
            ->assertTableActionVisible('downloadInvoice', $order)
            ->assertTableActionHidden('downloadInvoice', $withoutInvoice)
            ->assertSee('FTE-9001')
            ->assertDontSee('>Invoice<');

        $response = $this->actingAs($customer)->get(route('customer-orders.invoice', $order));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
        $this->assertStringContainsString('attachment', (string) $response->headers->get('content-disposition'));
        $this->assertStringNotContainsString('sharepoint.com', (string) $response->getContent());
        $response->assertHeaderMissing('location');
    }

    public function test_another_customer_cannot_download_the_invoice(): void
    {
        $owner = $this->customer();
        $other = User::factory()->create();
        $other->assignRole(User::ROLE_CUSTOMER);

        $order = Order::factory()->create([
            'user_id' => $owner->id,
            'status' => OrderStatus::Completed,
        ]);
        Invoice::query()->create([
            'order_id' => $order->id,
            'invoice_number' => 'FTE-9002',
            'invoice_date' => now()->toDateString(),
            'upload_date' => now()->toDateString(),
            'uploaded_by' => $owner->id,
            'sum_without_vat' => 10,
            'vat' => 0,
            'sum_inc_vat' => 10,
            'paid_amount' => 0,
            'paid' => false,
        ]);

        $this->actingAs($other)
            ->get(route('customer-orders.invoice', $order))
            ->assertForbidden();
    }

    private function customer(): User
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);
        Filament::setCurrentPanel(Filament::getPanel('customer'));

        return $customer;
    }
}
