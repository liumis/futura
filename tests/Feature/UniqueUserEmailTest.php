<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Admin\Resources\Customers\Pages\EditCustomer;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UniqueUserEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([User::ROLE_ADMIN, User::ROLE_CUSTOMER] as $role) {
            Role::findOrCreate($role, 'web');
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin());
    }

    public function test_customer_create_rejects_an_email_already_used_by_an_active_user(): void
    {
        $existing = User::factory()->create([
            'email' => 'taken@example.com',
            'is_active' => true,
            'company_name' => 'Taken Co',
        ]);
        $existing->assignRole(User::ROLE_CUSTOMER);

        Livewire::test(CreateCustomer::class)
            ->fillForm([
                'email' => 'Taken@example.com',
                'password' => 'customer-password',
                'company_name' => 'New Co',
                'is_active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['email']);

        $this->assertSame(1, User::query()->whereRaw('LOWER(email) = ?', ['taken@example.com'])->count());
    }

    public function test_customer_edit_rejects_an_email_already_used_by_an_inactive_user(): void
    {
        $inactive = User::factory()->create([
            'email' => 'inactive-owner@example.com',
            'is_active' => false,
            'company_name' => 'Inactive Co',
        ]);
        $inactive->assignRole(User::ROLE_CUSTOMER);

        $customer = User::factory()->create([
            'email' => 'editable-customer@example.com',
            'is_active' => true,
            'company_name' => 'Editable Co',
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        Livewire::test(EditCustomer::class, ['record' => $customer->getKey()])
            ->fillForm([
                'email' => 'inactive-owner@example.com',
                'company_name' => 'Editable Co',
            ])
            ->call('save')
            ->assertHasFormErrors(['email']);

        $this->assertSame('editable-customer@example.com', $customer->fresh()->email);
    }

    public function test_customer_can_keep_its_own_email(): void
    {
        $customer = User::factory()->create([
            'email' => 'same-customer@example.com',
            'is_active' => true,
            'company_name' => 'Same Co',
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        Livewire::test(EditCustomer::class, ['record' => $customer->getKey()])
            ->fillForm([
                'email' => 'same-customer@example.com',
                'company_name' => 'Same Co Updated',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Same Co Updated', $customer->fresh()->company_name);
    }

    public function test_double_click_email_edit_rejects_an_email_already_used_by_another_user(): void
    {
        $existing = User::factory()->create([
            'email' => 'list-taken@example.com',
            'is_active' => true,
            'company_name' => 'List Taken',
        ]);
        $existing->assignRole(User::ROLE_CUSTOMER);

        $customer = User::factory()->create([
            'email' => 'list-editable@example.com',
            'is_active' => true,
            'company_name' => 'List Editable',
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        Livewire::test(ListCustomers::class)
            ->callAction('doubleClickCellEdit', data: [
                'value' => 'list-taken@example.com',
            ], arguments: [
                'recordKey' => (string) $customer->id,
                'field' => 'email',
            ])
            ->assertNotified('Validation failed');

        $this->assertSame('list-editable@example.com', $customer->fresh()->email);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['email' => 'unique-email-admin@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);

        return $admin;
    }
}
