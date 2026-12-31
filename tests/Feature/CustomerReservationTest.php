<?php

namespace Tests\Feature;

use App\Enums\CargoStatus;
use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Enums\WarehouseImportStatus;
use App\Filament\Customer\Resources\Orders\Pages\CreateOrder;
use App\Filament\Customer\Resources\Reservations\Pages\ListReservations;
use App\Models\Cargo;
use App\Models\CargoItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\Reservation;
use App\Models\User;
use App\Models\WarehouseImport;
use App\Notifications\NewReservationNotification;
use App\Notifications\ReservationCancelledNotification;
use App\Notifications\ReservationCreatedNotification;
use App\Notifications\ReservationReadyNotification;
use App\Services\InAppNotificationPreferences;
use App\Services\ReservationService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerReservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_submit_of_upcoming_product_creates_a_reservation(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 0]);
        $this->upcoming($product, 6);

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 4)
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(0, Order::query()->count());
        $reservation = Reservation::query()->first();
        $this->assertNotNull($reservation);
        $this->assertSame(ReservationStatus::Reserved, $reservation->status);
        $this->assertSame($customer->id, $reservation->user_id);
        $this->assertSame(4, (int) $reservation->items()->first()?->amount);
    }

    public function test_waiting_reservation_emails_customer_and_notifies_staff(): void
    {
        Notification::fake();

        Role::findOrCreate('admin', 'web');
        InAppNotificationPreferences::clearCache();
        InAppNotificationPreferences::seedMissingDefaults();

        $admin = User::factory()->create(['email' => 'admin-new-reservation@example.com']);
        $admin->assignRole('admin');

        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 0]);
        $this->upcoming($product, 6);

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 4)
            ->call('create')
            ->assertHasNoFormErrors();

        $reservation = Reservation::query()->first();
        $this->assertNotNull($reservation);
        $this->assertSame(ReservationStatus::Reserved, $reservation->status);
        Notification::assertSentTo($customer, ReservationCreatedNotification::class);
        Notification::assertNotSentTo($customer, ReservationReadyNotification::class);
        Notification::assertSentTo($admin, NewReservationNotification::class);
    }

    public function test_customer_create_shows_make_reservation_action(): void
    {
        $customer = $this->customer();

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertSee('Reserve')
            ->assertSee('Submit order')
            ->assertDontSee('Save as draft')
            ->assertDontSee('Make reservation');
    }

    public function test_customer_cart_can_submit_and_reserve(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 2]);
        $this->upcoming($product, 5);

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertSee('data-order-cart-submit', false)
            ->assertSee('data-order-cart-reserve', false)
            ->set('data.order_amounts.'.$product->id, 3)
            ->mountAction('confirmOrderFromCart')
            ->assertActionMounted('confirmOrderFromCart')
            ->assertMountedActionModalSee('Submit order')
            ->assertMountedActionModalSee('Comment');

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 3)
            ->mountAction('reserveFromCart')
            ->assertActionMounted('reserveFromCart')
            ->assertMountedActionModalSee('Reserve')
            ->assertMountedActionModalSee('Reservations are valid for')
            ->assertMountedActionModalSee('7 days')
            ->assertMountedActionModalDontSee('Items in stock are held for 7 calendar days')
            ->assertMountedActionModalDontSee('Reserved items are held for 7 calendar days')
            ->assertMountedActionModalSee('Comment');
    }

    public function test_customer_expanded_cart_can_confirm_order_and_reserve(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 2]);
        $this->upcoming($product, 5);

        $component = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 3)
            ->mountAction('expandOrderCart')
            ->assertActionMounted('expandOrderCart')
            ->assertMountedActionModalSee('Confirm order')
            ->assertMountedActionModalSee('Reserve');

        $component
            ->mountAction('confirmOrderFromCart')
            ->assertActionMounted('confirmOrderFromCart')
            ->assertMountedActionModalSee('Submit order')
            ->assertMountedActionModalSee('Comment');

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 3)
            ->mountAction('expandOrderCart')
            ->mountAction('reserveFromCart')
            ->assertActionMounted('reserveFromCart')
            ->assertMountedActionModalSee('Reserve')
            ->assertMountedActionModalSee('Reservations are valid for')
            ->assertMountedActionModalSeeHtml('<strong>7 days</strong>')
            ->assertMountedActionModalDontSee('Items in stock are held for 7 calendar days')
            ->assertMountedActionModalSee('Comment');
    }

    public function test_customer_create_hides_quick_order(): void
    {
        $customer = $this->customer();

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->assertOk()
            ->assertActionHidden('quickOrder')
            ->assertDontSee('Quick order')
            ->assertDontSee('quick add');
    }

    public function test_customer_counts_split_in_stock_packages_and_upcoming_reserve(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 2]);
        $this->upcoming($product, 5);

        $html = Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 6)
            ->html();

        $this->assertMatchesRegularExpression('/data-customer-package-count[^>]*>2</', $html);
        $this->assertMatchesRegularExpression('/data-customer-reserve-count[^>]*>5</', $html);
    }

    public function test_make_reservation_creates_reservation_for_upcoming_items(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 0]);
        $this->upcoming($product, 6);

        $action = TestAction::make('makeReservation')->schemaComponent('content.form-actions', schema: '');

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 4)
            ->callAction($action, data: [
                'warehouse_comment' => 'Reserve these rolls.',
            ])
            ->assertHasNoFormErrors();

        $this->assertSame(0, Order::query()->count());
        $reservation = Reservation::query()->first();
        $this->assertNotNull($reservation);
        $this->assertSame(ReservationStatus::Reserved, $reservation->status);
        $this->assertSame($customer->id, $reservation->user_id);
        $this->assertSame('Reserve these rolls.', $reservation->warehouse_comment);
        $this->assertSame(4, (int) $reservation->items()->first()?->amount);
    }

    public function test_waiting_reservation_shows_out_of_stock_and_arrival_day(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create([
            'current_amount' => 0,
            'alternative_code' => 'WAITOCT22',
        ]);
        $this->upcoming($product, 6);

        $reservation = app(ReservationService::class)->createForUser($customer, [$product->id => 4]);

        $this->assertSame(ReservationStatus::Reserved, $reservation->status);
        $this->assertSame('Out of stock · OCT22', $reservation->lineItemsSummary()[0]['availability']);
        $this->assertSame('OCT22', $reservation->expectedArrivalLabel());
        $this->assertStringContainsString('Out of stock · OCT22', $reservation->productsSummary());

        Livewire::actingAs($customer)
            ->test(ListReservations::class)
            ->assertSee('Out of stock · OCT22')
            ->mountTableAction('quick_view', $reservation)
            ->assertMountedActionModalSee('Availability')
            ->assertMountedActionModalSee('Out of stock · OCT22')
            ->assertMountedActionModalDontSee('2026-10-22');
    }

    public function test_make_reservation_holds_in_stock_items_for_seven_calendar_days(): void
    {
        Carbon::setTestNow('2026-12-18 14:00:00');

        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 4]);

        $action = TestAction::make('makeReservation')->schemaComponent('content.form-actions', schema: '');

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 2)
            ->assertSee('data-order-page-reserve', false)
            ->callAction($action)
            ->assertHasNoFormErrors();

        $this->assertSame(0, Order::query()->count());
        $reservation = Reservation::query()->first();
        $this->assertNotNull($reservation);
        $this->assertSame(ReservationStatus::Ready, $reservation->status);
        $this->assertNotNull($reservation->expires_at);
        $this->assertSame('2026-12-25 14:00:00', $reservation->getRawOriginal('expires_at'));
        $this->assertSame(
            '2026-12-25 16:00:00',
            $reservation->expires_at->timezone('Europe/Vilnius')->format('Y-m-d H:i:s'),
        );
        $this->assertSame(2, (int) $reservation->items()->first()?->amount);
        $this->assertSame(2, (int) $reservation->items()->first()?->held_amount);
        $this->assertSame(2, (int) $product->fresh()->current_amount);

        Carbon::setTestNow();
    }

    public function test_make_reservation_holds_available_stock_and_waits_for_upcoming_items(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 2]);
        $this->upcoming($product, 5);

        $action = TestAction::make('makeReservation')->schemaComponent('content.form-actions', schema: '');

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 6)
            ->callAction($action)
            ->assertHasNoFormErrors();

        $this->assertSame(0, Order::query()->count());
        $reservation = Reservation::query()->first();
        $this->assertNotNull($reservation);
        $this->assertSame(ReservationStatus::Reserved, $reservation->status);
        $this->assertSame(5, (int) $reservation->items()->first()?->amount);
        $this->assertSame(2, (int) $reservation->items()->first()?->held_amount);
        $this->assertSame(0, (int) $product->fresh()->current_amount);
    }

    public function test_mixed_submit_keeps_in_stock_items_on_the_order(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 2]);
        $this->upcoming($product, 5);

        Livewire::actingAs($customer)
            ->test(CreateOrder::class)
            ->set('data.order_amounts.'.$product->id, 6)
            ->call('create')
            ->assertHasNoFormErrors();

        $order = Order::query()->first();
        $this->assertNotNull($order);
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertSame(2, (int) $order->orderItems()->first()?->amount);

        $reservation = Reservation::query()->first();
        $this->assertNotNull($reservation);
        $this->assertSame(3, (int) $reservation->items()->first()?->amount);
    }

    public function test_import_to_stock_marks_reservation_ready_and_emails_customer(): void
    {
        Notification::fake();

        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 0]);
        $this->upcoming($product, 3);
        $reservation = app(ReservationService::class)->createForUser($customer, [$product->id => 3]);

        $import = WarehouseImport::query()->create([
            'product_id' => $product->id,
            'cargo_id' => Cargo::query()->first()?->id,
            'cost' => 10,
            'base_cost' => 10,
            'overhead_cost' => 0,
            'received_date' => now()->toDateString(),
            'amount' => 3,
            'status' => WarehouseImportStatus::Pending,
        ]);

        $import->importToStock();

        $reservation->refresh();
        $this->assertSame(ReservationStatus::Ready, $reservation->status);
        $this->assertNotNull($reservation->expires_at);
        $this->assertSame(0, (int) $product->fresh()->current_amount);
        Notification::assertSentTo($customer, ReservationReadyNotification::class);
    }

    public function test_customer_reservation_quick_view_shows_every_reserved_item(): void
    {
        $customer = $this->customer();
        $white = Product::factory()->create([
            'alternative_code' => 'BORGA101WHITE30',
            'name' => '30',
            'current_amount' => 0,
        ]);
        $safari = Product::factory()->create([
            'alternative_code' => 'BORGA104SAFARI30',
            'name' => '30',
            'current_amount' => 0,
        ]);
        $reservation = Reservation::factory()->create([
            'user_id' => $customer->id,
            'status' => ReservationStatus::Ready,
            'ready_at' => now(),
            'expires_at' => now()->addDay(),
            'warehouse_comment' => 'Hold both rolls.',
        ]);
        $reservation->items()->create([
            'product_id' => $white->id,
            'amount' => 1,
        ]);
        $reservation->items()->create([
            'product_id' => $safari->id,
            'amount' => 1,
        ]);

        Livewire::actingAs($customer)
            ->test(ListReservations::class)
            ->assertSee('Details')
            ->mountTableAction('quick_view', $reservation)
            ->assertMountedActionModalSee('BORGA101WHITE30')
            ->assertMountedActionModalSee('BORGA104SAFARI30')
            ->assertMountedActionModalSee('Hold both rolls.')
            ->assertMountedActionModalSee('Reserved till')
            ->assertMountedActionModalSee('Items')
            ->assertMountedActionModalSee('Pallets');

        $reservation->load('items');
        $this->assertSame(2, $reservation->itemCount());
        $this->assertSame(1, $reservation->palletCount());
    }

    public function test_customer_reservation_list_shows_reserved_until(): void
    {
        Carbon::setTestNow('2026-12-19 10:00:00');

        $customer = $this->customer();
        $reservation = Reservation::factory()->create([
            'user_id' => $customer->id,
            'status' => ReservationStatus::Ready,
            'ready_at' => '2026-12-18 14:00:00',
            'expires_at' => '2026-12-25 14:00:00',
        ]);

        $label = $reservation->reservedUntilLabel();

        Livewire::actingAs($customer)
            ->test(ListReservations::class)
            ->assertSee('Reserved till')
            ->assertSee('Items')
            ->assertSee('Pallets')
            ->assertSee($label)
            ->assertDontSee('2026-12-25 16:00');

        $this->assertSame('6 d 4 h', $label);

        Carbon::setTestNow();
    }

    public function test_customer_can_confirm_a_ready_reservation_as_pending_order(): void
    {
        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 0]);
        $reservation = Reservation::factory()->create([
            'user_id' => $customer->id,
            'status' => ReservationStatus::Ready,
            'ready_at' => now(),
            'expires_at' => now()->addDay(),
            'warehouse_comment' => 'Original reservation comment.',
        ]);
        $reservation->items()->create([
            'product_id' => $product->id,
            'amount' => 2,
        ]);

        Livewire::actingAs($customer)
            ->test(ListReservations::class)
            ->mountTableAction('confirm', $reservation)
            ->assertMountedActionModalSee('Comment')
            ->setTableActionData([
                'warehouse_comment' => 'Updated before submit.',
            ])
            ->callMountedTableAction();

        $reservation->refresh();
        $this->assertSame(ReservationStatus::Converted, $reservation->status);
        $order = Order::query()->find($reservation->order_id);
        $this->assertNotNull($order);
        $this->assertSame(OrderStatus::Pending, $order->status);
        $this->assertTrue($order->stock_reserved);
        $this->assertSame($reservation->id, $order->reservation_id);
        $this->assertSame(2, (int) $order->orderItems()->first()?->amount);
        $this->assertSame('Updated before submit.', $order->warehouse_comment);
        $this->assertSame('Updated before submit.', $reservation->warehouse_comment);

        $order->update(['status' => OrderStatus::Rejected]);

        $this->assertFalse($order->fresh()->stock_reserved);
        $this->assertSame(2, (int) $product->fresh()->current_amount);
    }

    public function test_ready_reservation_is_cancelled_after_expiry_and_stock_is_released(): void
    {
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-18 16:00:00', 'Europe/Vilnius'));

        $customer = $this->customer();
        $product = Product::factory()->create(['current_amount' => 0]);
        $reservation = Reservation::factory()->create([
            'user_id' => $customer->id,
            'status' => ReservationStatus::Ready,
            'ready_at' => now()->subDays(5),
            'expires_at' => now()->subMinute(),
        ]);
        $reservation->items()->create([
            'product_id' => $product->id,
            'amount' => 2,
        ]);

        $cancelled = app(ReservationService::class)->cancelExpired();

        $this->assertSame(1, $cancelled);
        $this->assertSame(ReservationStatus::Cancelled, $reservation->fresh()->status);
        $this->assertSame(2, (int) $product->fresh()->current_amount);
        Notification::assertSentTo($customer, ReservationCancelledNotification::class);

        Carbon::setTestNow();
    }

    public function test_admin_create_order_can_reserve_for_customer(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        $admin = User::factory()->create(['email' => 'admin-reserve-create@example.com']);
        $admin->assignRole('admin');
        $customer = User::factory()->create(['email' => 'customer-admin-reserve@example.com']);
        $customer->assignRole(User::ROLE_CUSTOMER);
        $product = Product::factory()->create(['current_amount' => 4]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $action = TestAction::make('makeReservation')->schemaComponent('content.form-actions', schema: '');

        Livewire::actingAs($admin)
            ->test(\App\Filament\Admin\Resources\Orders\Pages\CreateOrder::class)
            ->assertSee('Reserve')
            ->assertSee('data-order-cart-reserve', false)
            ->set('data.user_id', $customer->id)
            ->set('data.order_amounts.'.$product->id, 2)
            ->callAction($action)
            ->assertHasNoFormErrors();

        $this->assertSame(0, Order::query()->count());
        $reservation = Reservation::query()->first();
        $this->assertNotNull($reservation);
        $this->assertSame($customer->id, $reservation->user_id);
        $this->assertSame(ReservationStatus::Ready, $reservation->status);
        $this->assertSame(2, (int) $product->fresh()->current_amount);
    }

    private function customer(): User
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);
        Filament::setCurrentPanel(Filament::getPanel('customer'));

        return $customer;
    }

    private function upcoming(Product $product, int $amount): void
    {
        $cargo = Cargo::factory()->create([
            'status' => CargoStatus::Shipped,
            'estimated_arrival' => '2026-10-22',
        ]);
        $cargo->cargoItems()->delete();
        CargoItem::factory()->create([
            'cargo_id' => $cargo->id,
            'product_id' => $product->id,
            'amount' => $amount,
        ]);
    }
}
