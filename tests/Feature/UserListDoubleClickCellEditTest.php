<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Filament\Admin\Resources\Users\Pages\ListUsers;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserListDoubleClickCellEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_list_marks_name_company_email_for_double_click_edit(): void
    {
        $this->actingAsAdmin();

        Role::findOrCreate(User::ROLE_CUSTOMER);
        $customer = User::factory()->create([
            'name' => 'Linus',
            'surname' => 'Lauritzon',
            'company_name' => 'Lauritzon AB',
            'email' => 'linus@import.futura.local',
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $html = Livewire::test(ListCustomers::class)->html();

        // Name is toggleable-hidden by default on Customers; company stays visible.
        $this->assertStringContainsString('data-ss-cell-field="company_name"', $html);
        $this->assertStringContainsString('data-ss-cell-field="email"', $html);
        $this->assertStringContainsString('data-ss-record-key="'.$customer->id.'"', $html);
        $this->assertStringContainsString('Double-click to edit', $html);
        $this->assertStringContainsString('Lauritzon AB', $html);
    }

    public function test_double_click_edit_updates_customer_fields(): void
    {
        $this->actingAsAdmin();

        Role::findOrCreate(User::ROLE_CUSTOMER);
        $customer = User::factory()->create([
            'name' => 'Old',
            'surname' => 'Name',
            'company_name' => 'Old Co',
            'email' => 'old@import.futura.local',
            'company_country' => 'LT',
            'payment_term' => 14,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        Livewire::test(ListCustomers::class)
            ->callAction('doubleClickCellEdit', data: [
                'value' => 'New First Last',
            ], arguments: [
                'recordKey' => (string) $customer->id,
                'field' => 'full_name',
            ])
            ->assertHasNoActionErrors()
            ->callAction('doubleClickCellEdit', data: [
                'value' => 'New Company UAB',
            ], arguments: [
                'recordKey' => (string) $customer->id,
                'field' => 'company_name',
            ])
            ->assertHasNoActionErrors()
            ->callAction('doubleClickCellEdit', data: [
                'value' => 'new@import.futura.local',
            ], arguments: [
                'recordKey' => (string) $customer->id,
                'field' => 'email',
            ])
            ->assertHasNoActionErrors();

        $customer->refresh();
        $this->assertSame('New', $customer->name);
        $this->assertSame('First Last', $customer->surname);
        $this->assertSame('New Company UAB', $customer->company_name);
        $this->assertSame('new@import.futura.local', $customer->email);
    }

    public function test_users_list_also_supports_double_click_edit(): void
    {
        $this->actingAsAdmin();

        Role::findOrCreate(User::ROLE_CUSTOMER);
        $customer = User::factory()->create([
            'email' => 'users-list@import.futura.local',
            'is_active' => true,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $html = Livewire::test(ListUsers::class)->html();

        $this->assertStringContainsString('data-ss-cell-field="full_name"', $html);
        $this->assertStringContainsString('data-ss-cell-field="company_name"', $html);
        $this->assertStringContainsString('data-ss-cell-field="email"', $html);
        $this->assertStringContainsString('data-ss-record-key="'.$customer->id.'"', $html);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');

        $admin = User::factory()->create(['email' => 'admin-user-cell@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
