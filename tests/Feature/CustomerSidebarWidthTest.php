<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerSidebarWidthTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_panel_uses_a_narrow_sidebar(): void
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);

        $this->actingAs($customer)
            ->get('/customer/orders')
            ->assertOk()
            ->assertSee('--sidebar-width: 10rem', false)
            ->assertDontSee('--sidebar-width: 20rem', false)
            ->assertSee('Edit profile')
            ->assertSee($customer->email);
    }

    public function test_customer_sidebar_shows_in_progress_order_and_active_reservation_counts(): void
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);
        $other = User::factory()->create();
        $other->assignRole(User::ROLE_CUSTOMER);

        Order::factory()->create(['user_id' => $customer->id, 'status' => OrderStatus::Pending]);
        Order::factory()->create(['user_id' => $customer->id, 'status' => OrderStatus::Approved]);
        Order::factory()->create(['user_id' => $customer->id, 'status' => OrderStatus::Shipped]);
        Order::factory()->create(['user_id' => $customer->id, 'status' => OrderStatus::Draft]);
        Order::factory()->create(['user_id' => $customer->id, 'status' => OrderStatus::Completed]);
        Order::factory()->create(['user_id' => $customer->id, 'status' => OrderStatus::Rejected]);
        Order::factory()->create(['user_id' => $other->id, 'status' => OrderStatus::Pending]);

        Reservation::factory()->create(['user_id' => $customer->id, 'status' => ReservationStatus::Reserved]);
        Reservation::factory()->create(['user_id' => $customer->id, 'status' => ReservationStatus::Ready]);
        Reservation::factory()->create(['user_id' => $customer->id, 'status' => ReservationStatus::Converted]);
        Reservation::factory()->create(['user_id' => $customer->id, 'status' => ReservationStatus::Cancelled]);
        Reservation::factory()->create(['user_id' => $other->id, 'status' => ReservationStatus::Reserved]);

        $this->actingAs($customer)
            ->get('/customer/orders')
            ->assertOk()
            ->assertSee('My orders (3)')
            ->assertSee('My reservations (2)')
            ->assertSee('fi-sidebar-new-order', false)
            ->assertSee('NEW')
            ->assertDontSee('New order')
            ->assertDontSee('My orders (4)')
            ->assertDontSee('My reservations (3)');
    }

    public function test_customer_profile_uses_the_panel_layout_and_hides_customer_level(): void
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);

        $this->actingAs($customer)
            ->get('/customer/profile')
            ->assertOk()
            ->assertSee('fi-sidebar', false)
            ->assertSee('--sidebar-width: 10rem', false)
            ->assertDontSee('fi-simple-layout', false)
            ->assertSee('Edit profile')
            ->assertSee('Company name')
            ->assertSee('Change password')
            ->assertDontSee('New password')
            ->assertDontSee('Customer level');
    }

    public function test_admin_panel_keeps_the_existing_sidebar_width(): void
    {
        Role::findOrCreate(User::ROLE_ADMIN, 'web');
        $admin = User::factory()->create();
        $admin->assignRole(User::ROLE_ADMIN);

        $this->actingAs($admin)
            ->get('/orders')
            ->assertOk()
            ->assertSee('--sidebar-width: 15rem', false);
    }
}
