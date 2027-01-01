<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Filament\Admin\Resources\Orders\Pages\EditOrder;
use App\Filament\Admin\Resources\Orders\Pages\ListOrders;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Reservation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderAdminCancelTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_cancel_a_confirmed_order_and_stock_is_restored(): void
    {
        $this->actingAsAdmin();

        $product = Product::factory()->create(['current_amount' => 10]);
        $order = $this->orderWithItem($product, 4, OrderStatus::Draft);

        $order->update(['status' => OrderStatus::Approved]);
        $this->assertSame(6, (int) $product->fresh()->current_amount);
        $this->assertTrue($order->fresh()->stock_reserved);

        Livewire::test(ListOrders::class)
            ->assertTableActionVisible('cancelOrder', $order)
            ->callTableAction('cancelOrder', $order)
            ->assertHasNoTableActionErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertFalse($order->stock_reserved);
        $this->assertSame(10, (int) $product->fresh()->current_amount);

        Livewire::test(ListOrders::class)
            ->assertTableActionHidden('cancelOrder', $order)
            ->assertSee('Cancelled');
    }

    public function test_admin_can_cancel_a_pending_order_from_the_edit_page(): void
    {
        $this->actingAsAdmin();

        $product = Product::factory()->create(['current_amount' => 10]);
        $order = $this->orderWithItem($product, 3, OrderStatus::Pending);

        Livewire::test(EditOrder::class, ['record' => $order->getKey()])
            ->assertActionVisible('cancelOrder')
            ->callAction('cancelOrder')
            ->assertHasNoActionErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertSame(10, (int) $product->fresh()->current_amount);
        $this->assertFalse($order->stock_reserved);
    }

    public function test_admin_cancel_of_a_reservation_pending_order_restores_held_stock(): void
    {
        $this->actingAsAdmin();

        $customer = User::factory()->create();
        $product = Product::factory()->create(['current_amount' => 0]);
        $reservation = Reservation::factory()->create([
            'user_id' => $customer->id,
            'status' => ReservationStatus::Converted,
        ]);
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Pending,
            'stock_reserved' => true,
            'reservation_id' => $reservation->id,
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => 2,
        ]);

        Livewire::test(ListOrders::class)
            ->callTableAction('cancelOrder', $order)
            ->assertHasNoTableActionErrors();

        $order->refresh();
        $this->assertSame(OrderStatus::Cancelled, $order->status);
        $this->assertFalse($order->stock_reserved);
        $this->assertSame(2, (int) $product->fresh()->current_amount);
    }

    public function test_manager_cannot_see_or_use_cancel(): void
    {
        $this->actingAsManager();

        $product = Product::factory()->create(['current_amount' => 10]);
        $order = $this->orderWithItem($product, 4, OrderStatus::Draft);
        $order->update(['status' => OrderStatus::Approved]);

        Livewire::test(ListOrders::class)
            ->assertTableActionHidden('cancelOrder', $order);

        try {
            $order->update(['status' => OrderStatus::Cancelled]);
            $this->fail('A manager should not be able to cancel an order.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $order->refresh();
        $this->assertSame(OrderStatus::Approved, $order->status);
        $this->assertSame(6, (int) $product->fresh()->current_amount);
        $this->assertTrue($order->stock_reserved);
    }

    private function orderWithItem(Product $product, int $amount, OrderStatus $status): Order
    {
        $order = Order::factory()->create([
            'status' => $status,
            'stock_reserved' => false,
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'amount' => $amount,
        ]);

        return $order->fresh(['orderItems']);
    }

    private function actingAsAdmin(): User
    {
        return $this->actingAsStaff(User::ROLE_ADMIN, 'admin-order-cancel@example.com');
    }

    private function actingAsManager(): User
    {
        return $this->actingAsStaff(User::ROLE_MANAGER, 'manager-order-cancel@example.com');
    }

    private function actingAsStaff(string $role, string $email): User
    {
        Role::findOrCreate($role, 'web');
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        $user = User::factory()->create(['email' => $email]);
        $user->assignRole($role);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($user);

        return $user;
    }
}
