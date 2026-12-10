<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Resources\Orders\Pages\ListOrders;
use App\Models\InvoiceSeries;
use App\Models\MailTemplate;
use App\Models\Order;
use App\Models\ShippingSetting;
use App\Models\User;
use App\Services\FulfillmentOrderMailer;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerNoShippingTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_shipping_customer_uses_alternate_fulfillment_template_and_omits_address(): void
    {
        $normal = MailTemplate::query()->create([
            'name' => 'Normal fulfillment',
            'subject' => 'Ship order',
            'text' => 'Please prepare for dispatch {order_id}',
        ]);
        $noShip = MailTemplate::query()->create([
            'name' => 'No shipping fulfillment',
            'subject' => 'No ship order',
            'text' => 'Pickup / already on site — order {order_id}',
        ]);

        ShippingSetting::query()->create([
            'name' => 'Default',
            'is_default' => true,
            'items_on_euroaluse' => 1,
            'euroaluse_price' => 0,
            'default_buffer' => 0,
            'fulfillment_mail_template_id' => $normal->id,
            'fulfillment_mail_template_no_shipping_id' => $noShip->id,
        ]);

        Role::findOrCreate(User::ROLE_CUSTOMER);
        $customer = User::factory()->create([
            'company_name' => 'Sister Co',
            'company_shipping_address' => 'Should Not Appear Street 1',
            'no_shipping' => true,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $body = FulfillmentOrderMailer::buildBody(55, [1 => 2], $customer);
        $subject = FulfillmentOrderMailer::defaultSubject(55, $customer);

        $this->assertStringContainsString('Pickup / already on site — order 55', $body);
        $this->assertStringContainsString('No shipping — goods already on site', $body);
        $this->assertStringNotContainsString('Should Not Appear Street 1', $body);
        $this->assertStringContainsString('No ship order', $subject);
        $this->assertArrayNotHasKey(OrderStatus::Shipped->value, OrderResource::statusOptionsForCustomer($customer));
    }

    public function test_completing_no_shipping_order_creates_invoice_and_blocks_shipped(): void
    {
        Role::findOrCreate('admin');
        Role::findOrCreate(User::ROLE_CUSTOMER);

        $admin = User::factory()->create(['email' => 'admin-no-ship@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        InvoiceSeries::query()->create([
            'prefix' => 'FTE',
            'first_item_no' => 1,
            'is_default' => true,
        ]);

        $customer = User::factory()->create([
            'company_name' => 'No Ship Buyer',
            'company_country' => 'Lithuania',
            'no_shipping' => true,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Approved,
            'amount' => 100,
            'shipping_cost' => 0,
        ]);

        Livewire::test(ListOrders::class)
            ->mountTableAction('changeStatus', $order)
            ->setTableActionData([
                'status' => OrderStatus::Shipped->value,
            ])
            ->callMountedTableAction();

        $this->assertSame(OrderStatus::Approved, $order->fresh()->status);
        $this->assertDatabaseMissing('invoices', ['order_id' => $order->id]);

        Livewire::test(ListOrders::class)
            ->mountTableAction('changeStatus', $order)
            ->setTableActionData([
                'status' => OrderStatus::Completed->value,
            ])
            ->callMountedTableAction();

        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
        $this->assertDatabaseHas('invoices', ['order_id' => $order->id]);
    }
}
