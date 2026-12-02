<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerResourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_list_shows_only_customer_role_users(): void
    {
        $this->actingAsAdmin();

        $customer = User::factory()->create([
            'email' => 'only-customer@example.com',
            'company_name' => 'Client Co',
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $staff = User::factory()->create([
            'email' => 'only-staff@example.com',
        ]);
        $staff->assignRole(User::ROLE_MANAGER);

        Livewire::test(ListCustomers::class)
            ->assertCanSeeTableRecords([$customer])
            ->assertCanNotSeeTableRecords([$staff]);

        $this->assertTrue(CustomerResource::canViewAny());
    }

    public function test_project_manager_cannot_view_customers_resource(): void
    {
        Role::findOrCreate(User::ROLE_PROJECT_MANAGER, 'web');

        $pm = User::factory()->create(['email' => 'pm-customers@example.com']);
        $pm->assignRole(User::ROLE_PROJECT_MANAGER);

        $this->actingAs($pm);

        $this->assertFalse(CustomerResource::canViewAny());
    }

    private function actingAsAdmin(): User
    {
        foreach ([
            User::ROLE_ADMIN,
            User::ROLE_MANAGER,
            User::ROLE_CUSTOMER,
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $admin = User::factory()->create(['email' => 'admin-customers@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);
        $this->actingAs($admin);

        return $admin;
    }
}
