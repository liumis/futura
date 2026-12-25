<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Admin\Resources\Customers\Pages\EditCustomer;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerNameFieldsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_CUSTOMER] as $role) {
            Role::findOrCreate($role, 'web');
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_customer_can_be_saved_without_a_contact_person_name(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create([
            'name' => 'Hans Reinke Handelsgesellschaft m.b.H',
            'surname' => null,
            'email' => 'company-only-customer@example.com',
            'company_name' => 'Hans Reinke Handelsgesellschaft m.b.H',
            'is_active' => true,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $this->actingAs($admin);

        Livewire::test(EditCustomer::class, ['record' => $customer->getKey()])
            ->fillForm([
                'name' => null,
                'surname' => null,
                'company_name' => 'Hans Reinke Handelsgesellschaft m.b.H',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $customer->refresh();

        $this->assertNull($customer->name);
        $this->assertNull($customer->surname);
        $this->assertSame('Hans Reinke Handelsgesellschaft m.b.H', $customer->company_name);
        $this->assertSame('Hans Reinke Handelsgesellschaft m.b.H', $customer->displayName());
    }

    public function test_customer_create_requires_company_name_and_not_person_name(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(CreateCustomer::class)
            ->fillForm([
                'name' => null,
                'surname' => null,
                'email' => 'new-company-customer@example.com',
                'password' => 'customer-password',
                'company_name' => null,
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['company_name' => 'required'])
            ->assertHasNoFormErrors(['name', 'surname']);

        Livewire::test(CreateCustomer::class)
            ->fillForm([
                'name' => null,
                'surname' => null,
                'email' => 'new-company-customer@example.com',
                'password' => 'customer-password',
                'company_name' => 'Company Only UAB',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $customer = User::query()->where('email', 'new-company-customer@example.com')->first();

        $this->assertNotNull($customer);
        $this->assertNull($customer->name);
        $this->assertNull($customer->surname);
        $this->assertSame('Company Only UAB', $customer->displayName());
        $this->assertTrue($customer->hasRole(User::ROLE_CUSTOMER));
        $this->assertSame(30, (int) $customer->payment_term);
    }

    public function test_staff_user_still_requires_first_name_and_surname(): void
    {
        $admin = $this->admin();
        $manager = User::factory()->create([
            'name' => 'Jonas',
            'surname' => 'Jonaitis',
            'email' => 'staff-name-required@example.com',
        ]);
        $manager->assignRole(User::ROLE_MANAGER);
        $roleId = Role::findByName(User::ROLE_MANAGER, 'web')->getKey();

        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $manager->getKey()])
            ->fillForm([
                'name' => null,
                'surname' => null,
                'roles' => [$roleId],
            ])
            ->call('save')
            ->assertHasFormErrors(['name' => 'required', 'surname' => 'required']);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['email' => 'customer-name-admin@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);

        return $admin;
    }
}
