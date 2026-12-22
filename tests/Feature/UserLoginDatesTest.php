<?php

namespace Tests\Feature;

use App\Filament\Admin\Auth\Login;
use App\Filament\Admin\Resources\Customers\Pages\EditCustomer;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Filament\Customer\Auth\Login as CustomerLogin;
use App\Models\User;
use App\Services\Impersonation;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserLoginDatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_password_change_and_successful_login_are_stored_and_shown_on_the_customer_page(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-22 07:59:51', 'UTC'));

        foreach ([User::ROLE_ADMIN, User::ROLE_CUSTOMER] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $admin = User::factory()->create(['email' => 'dates-admin@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);

        $customer = User::factory()->create([
            'email' => 'dates-customer@example.com',
            'company_name' => 'Dates Co',
            'password' => 'first-password',
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $this->assertSame('2026-12-22 07:59:51', $customer->fresh()->password_changed_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($customer->fresh()->last_login_at);

        Carbon::setTestNow(Carbon::parse('2026-12-22 08:15:00', 'UTC'));
        $customer->forceFill(['password' => 'second-password'])->save();
        $this->assertSame('2026-12-22 08:15:00', $customer->fresh()->password_changed_at?->utc()->format('Y-m-d H:i:s'));

        Filament::setCurrentPanel(Filament::getPanel('customer'));
        Livewire::test(CustomerLogin::class)
            ->fillForm([
                'email' => $customer->email,
                'password' => 'second-password',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertSame('2026-12-22 08:15:00', $customer->fresh()->last_login_at?->utc()->format('Y-m-d H:i:s'));

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(EditCustomer::class, ['record' => $customer->getKey()])
            ->assertOk()
            ->assertSee('Password set')
            ->assertSee('Last login')
            ->assertSee('2026-12-22 10:15');

        Livewire::test(ListCustomers::class)
            ->assertOk()
            ->assertSee('Password set')
            ->assertSee('Last login')
            ->assertSee('2026-12-22 10:15');
    }

    public function test_password_saved_on_the_customer_edit_page_works_on_customer_login(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_CUSTOMER] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $admin = User::factory()->create(['email' => 'edit-password-admin@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);

        $customer = User::factory()->create([
            'name' => 'Edit',
            'surname' => 'Customer',
            'email' => 'edit-password-customer@example.com',
            'company_name' => 'Edit Password Co',
            'password' => 'old-customer-password',
            'is_active' => true,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(EditCustomer::class, ['record' => $customer->getKey()])
            ->fillForm([
                'password' => 'new-customer-password',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $customer->refresh();
        $this->assertTrue(Hash::check('new-customer-password', (string) $customer->password));
        $this->assertFalse(Hash::check('old-customer-password', (string) $customer->password));

        auth()->logout();
        Filament::setCurrentPanel(Filament::getPanel('customer'));

        Livewire::test(CustomerLogin::class)
            ->fillForm([
                'email' => $customer->email,
                'password' => 'new-customer-password',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($customer);
    }

    public function test_customer_edit_can_save_a_password_when_surname_is_empty(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_CUSTOMER] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $admin = User::factory()->create(['email' => 'empty-surname-admin@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);

        $customer = User::factory()->create([
            'name' => 'Hans Reinke Handelsgesellschaft m.b.H',
            'surname' => null,
            'email' => 'empty-surname-customer@example.com',
            'company_name' => 'Hans Reinke Handelsgesellschaft m.b.H',
            'password' => 'old-customer-password',
            'is_active' => true,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(EditCustomer::class, ['record' => $customer->getKey()])
            ->fillForm([
                'password' => 'new-customer-password',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $customer->refresh();
        $this->assertTrue(Hash::check('new-customer-password', (string) $customer->password));

        auth()->logout();
        Filament::setCurrentPanel(Filament::getPanel('customer'));

        Livewire::test(CustomerLogin::class)
            ->fillForm([
                'email' => $customer->email,
                'password' => 'new-customer-password',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($customer);
    }

    public function test_password_saved_on_the_user_edit_page_works_on_customer_login(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_CUSTOMER] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $admin = User::factory()->create(['email' => 'user-edit-password-admin@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);

        $customer = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'user-edit-password-customer@example.com',
            'company_name' => 'User Edit Password Co',
            'password' => 'old-customer-password',
            'is_active' => true,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);
        $roleId = Role::findByName(User::ROLE_CUSTOMER, 'web')->getKey();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $customer->getKey()])
            ->fillForm([
                'roles' => [$roleId],
                'password' => 'new-customer-password',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $customer->refresh();
        $this->assertTrue(Hash::check('new-customer-password', (string) $customer->getAuthPassword()));
        $this->assertTrue(password_get_info((string) $customer->getAuthPassword())['algoName'] === 'bcrypt');

        auth()->logout();
        Filament::setCurrentPanel(Filament::getPanel('customer'));

        Livewire::test(CustomerLogin::class)
            ->fillForm([
                'email' => $customer->email,
                'password' => 'new-customer-password',
            ])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($customer);
    }

    public function test_failed_login_and_impersonation_do_not_change_last_login(): void
    {
        foreach ([User::ROLE_ADMIN, User::ROLE_MANAGER] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $admin = User::factory()->create(['email' => 'switch-admin@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);
        $staff = User::factory()->create(['email' => 'switch-staff@example.com']);
        $staff->assignRole(User::ROLE_MANAGER);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(Login::class)
            ->fillForm([
                'email' => $staff->email,
                'password' => 'wrong-password',
            ])
            ->call('authenticate');

        $this->assertNull($staff->fresh()->last_login_at);

        $this->actingAs($admin);
        Impersonation::start($staff);

        $this->assertNull($staff->fresh()->last_login_at);
        $this->assertNull($admin->fresh()->last_login_at);

        Impersonation::stop();

        $this->assertNull($admin->fresh()->last_login_at);
    }
}
