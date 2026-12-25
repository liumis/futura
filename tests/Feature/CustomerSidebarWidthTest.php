<?php

namespace Tests\Feature;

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
            ->assertDontSee('--sidebar-width: 20rem', false);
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
