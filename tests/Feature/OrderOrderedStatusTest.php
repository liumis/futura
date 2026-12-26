<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Resources\Orders\Pages\ListOrders;
use App\Models\Order;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderOrderedStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_warehouse_email_is_tied_to_ordered_not_confirmed(): void
    {
        $this->assertFalse(OrderResource::isTransitionToOrdered(OrderStatus::Approved, OrderStatus::Pending));
        $this->assertTrue(OrderResource::isTransitionToOrdered(OrderStatus::Ordered, OrderStatus::Pending));
        $this->assertTrue(OrderResource::isTransitionToOrdered(OrderStatus::Ordered, OrderStatus::Approved));
        $this->assertFalse(OrderResource::isTransitionToOrdered(OrderStatus::Ordered, OrderStatus::Ordered));
    }

    public function test_manager_can_confirm_a_pending_order_without_sending_it_to_the_warehouse(): void
    {
        $this->actingAsAdmin();
        $order = Order::factory()->create([
            'status' => OrderStatus::Pending,
            'warehouse_email_sent_at' => null,
        ]);

        Livewire::test(ListOrders::class)
            ->mountTableAction('changeStatus', $order)
            ->setTableActionData([
                'status' => OrderStatus::Approved->value,
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::Approved, $order->status);
        $this->assertNull($order->warehouse_email_sent_at);
    }

    public function test_manager_can_mark_a_pending_order_as_ordered(): void
    {
        $this->actingAsAdmin();
        $order = Order::factory()->create([
            'status' => OrderStatus::Pending,
            'warehouse_email_sent_at' => null,
        ]);

        Livewire::test(ListOrders::class)
            ->mountTableAction('changeStatus', $order)
            ->setTableActionData([
                'status' => OrderStatus::Ordered->value,
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::Ordered, $order->status);
        $this->assertNull($order->warehouse_email_sent_at);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate(User::ROLE_ADMIN);
        Role::findOrCreate(User::ROLE_CUSTOMER);

        $admin = User::factory()->create(['email' => 'admin-ordered-status@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
