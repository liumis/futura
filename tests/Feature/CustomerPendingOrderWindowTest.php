<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Filament\Customer\Resources\Orders\Pages\CreateOrder;
use App\Filament\Customer\Resources\Orders\Pages\EditOrder;
use App\Filament\Customer\Resources\Orders\Pages\ListOrders;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\PendingOrderAutoConfirm;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerPendingOrderWindowTest extends TestCase
{
    use RefreshDatabase;

    public function test_submitted_order_is_pending_and_editable_for_two_hours(): void
    {
        $customer = $this->customer();
        Product::factory()->create();

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->first();
        $this->assertNotNull($order);
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertNotNull($order->submitted_at);
        $this->assertTrue($order->isCustomerEditable());

        Livewire::actingAs($customer)
            ->test(ListOrders::class)
            ->assertCanSeeTableRecords([$order])
            ->assertSee('Edit');
    }

    public function test_pending_order_locks_after_two_hours_and_auto_confirms(): void
    {
        Carbon::setTestNow('2026-12-24 10:00:00');

        $customer = $this->customer();
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Pending,
            'submitted_at' => now()->subHours(2)->subMinute(),
        ]);

        $this->assertFalse($order->fresh()->isCustomerEditable());

        Livewire::actingAs($customer)
            ->test(EditOrder::class, ['record' => $order->getKey()])
            ->assertForbidden();

        $confirmed = app(PendingOrderAutoConfirm::class)->confirmExpired();

        $this->assertSame(1, $confirmed);
        $this->assertSame(OrderStatus::Approved, $order->fresh()->status);
        $this->assertNotSame(OrderStatus::Ordered, $order->fresh()->status);

        Carbon::setTestNow();
    }

    public function test_draft_stays_editable_and_is_not_auto_confirmed(): void
    {
        Carbon::setTestNow('2026-12-24 10:00:00');

        $customer = $this->customer();
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Draft,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $this->assertTrue($order->fresh()->isCustomerEditable());
        $this->assertSame(0, app(PendingOrderAutoConfirm::class)->confirmExpired());
        $this->assertSame(OrderStatus::Draft, $order->fresh()->status);

        Livewire::actingAs($customer)
            ->test(EditOrder::class, ['record' => $order->getKey()])
            ->assertOk();

        Carbon::setTestNow();
    }

    public function test_customer_can_edit_pending_order_inside_the_window(): void
    {
        Carbon::setTestNow('2026-12-24 10:00:00');

        $customer = $this->customer();
        $order = Order::factory()->create([
            'user_id' => $customer->id,
            'status' => OrderStatus::Pending,
            'submitted_at' => now()->subHour(),
        ]);

        Livewire::actingAs($customer)
            ->test(EditOrder::class, ['record' => $order->getKey()])
            ->assertOk()
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(OrderStatus::Pending, $order->fresh()->status);
        $this->assertSame('2026-12-24 09:00:00', $order->fresh()->submitted_at?->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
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
