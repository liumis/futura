<?php

namespace Tests\Feature;

use App\Enums\SystemEmailType;
use App\Filament\Admin\Resources\Orders\Pages\CreateOrder as AdminCreateOrder;
use App\Filament\Admin\Resources\Orders\Pages\EditOrder as AdminEditOrder;
use App\Filament\Customer\Resources\Orders\Pages\CreateOrder;
use App\Models\Order;
use App\Models\ShippingSetting;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\FulfillmentOrderMailer;
use App\Services\SystemMail;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerCourierOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_can_order_with_own_courier_and_label_is_attached_to_dsv_email(): void
    {
        Storage::fake((string) config('filesystems.default', 'local'));
        Mail::fake();

        $customer = $this->customer();
        $label = UploadedFile::fake()->create('courier-label.pdf', 80, 'application/pdf');

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertFormFieldIsVisible('customer_courier')
            ->assertSee('I will collect with my own courier and send the label')
            ->assertFormFieldIsHidden('attachment')
            ->fillForm([
                'customer_courier' => true,
            ])
            ->assertFormFieldIsVisible('attachment')
            ->fillForm([
                'customer_courier' => true,
                'attachment' => $label,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->first();
        $this->assertNotNull($order);
        $this->assertTrue($order->customer_courier);
        $this->assertNotNull($order->attachment);
        $this->assertSame('courier-label.pdf', $order->attachment_name);
        Storage::disk($order->courierLabelDisk())->assertExists((string) $order->attachment);
        $this->assertStringContainsString('Customer courier:', FulfillmentOrderMailer::preview($order));

        $this->prepareWarehouseMail();
        $admin = $this->admin();

        Livewire::actingAs($admin)
            ->test(AdminEditOrder::class, ['record' => $order->getKey()])
            ->callAction('emailToWarehouse', data: [
                'to_emails' => 'warehouse@example.com',
                'cc_emails' => '',
                'email_subject' => 'Order '.$order->id,
                'email_body' => 'Please prepare order '.$order->id,
            ])
            ->assertSet('warehouseEmailResult.ok', true);

        $order->refresh();
        $this->assertNotNull($order->warehouse_email_sent_at);
    }

    public function test_customer_courier_requires_the_label_attachment(): void
    {
        $customer = $this->customer();

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->fillForm([
                'customer_courier' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['attachment']);

        $this->assertSame(0, Order::query()->count());
    }

    public function test_no_shipping_customer_does_not_see_own_courier_option(): void
    {
        $customer = $this->customer(['no_shipping' => true]);

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertFormFieldIsHidden('customer_courier')
            ->assertFormFieldIsHidden('attachment');
    }

    public function test_admin_create_form_shows_own_courier_option(): void
    {
        $admin = $this->admin();
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::actingAs($admin)
            ->test(AdminCreateOrder::class)
            ->assertFormFieldIsVisible('customer_courier');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function customer(array $attributes = []): User
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create($attributes);
        $customer->assignRole(User::ROLE_CUSTOMER);
        Filament::setCurrentPanel(Filament::getPanel('customer'));

        return $customer;
    }

    private function admin(): User
    {
        Role::findOrCreate(User::ROLE_ADMIN, 'web');
        $admin = User::factory()->create(['email' => 'admin-courier@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $admin;
    }

    private function prepareWarehouseMail(): void
    {
        SystemSetting::instance()->update([
            'email_test_mode' => false,
            'email_toggles' => SystemEmailType::defaultToggles(),
        ]);
        SystemMail::clearCache();

        ShippingSetting::query()->delete();
        ShippingSetting::query()->create([
            'name' => 'Default',
            'is_default' => true,
            'items_on_euroaluse' => 1,
            'euroaluse_price' => 0,
            'default_buffer' => 0,
            'fulfillment_warehouse_email' => 'warehouse@example.com',
        ]);
    }
}
