<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerOrdersColumnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_list_shows_orders_count_and_last_order_date(): void
    {
        Role::findOrCreate('admin');
        Role::findOrCreate(User::ROLE_CUSTOMER);

        $admin = User::factory()->create(['email' => 'admin-customer-orders@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $customer = User::factory()->create([
            'company_name' => 'Orders Count Co',
            'is_active' => true,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Approved,
            'order_date' => '2026-01-10',
        ]);
        Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Completed,
            'order_date' => '2026-03-15',
        ]);

        $html = Livewire::test(ListCustomers::class)->html();

        $this->assertStringContainsString('Orders', $html);
        $this->assertStringContainsString('Last order', $html);
        $this->assertStringContainsString('2026-03-15', $html);

        $ordersUrl = OrderResource::getUrl('index', [
            'tableFilters' => [
                'user_id' => [
                    'value' => (string) $customer->getKey(),
                ],
            ],
        ]);
        $this->assertStringContainsString(e($ordersUrl), $html);
        $this->assertMatchesRegularExpression('/\b2\b/', strip_tags($html));
    }
}
