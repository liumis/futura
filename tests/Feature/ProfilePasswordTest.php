<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\EditProfile;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProfilePasswordTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_hides_password_fields_until_change_password_is_clicked(): void
    {
        $admin = $this->actingAsAdmin();

        Livewire::test(EditProfile::class)
            ->assertOk()
            ->assertSee('Change password')
            ->assertDontSee('New password')
            ->assertDontSee('Confirm new password')
            ->assertDontSee('Current password')
            ->callAction(TestAction::make('startChangingPassword')->schemaComponent(true))
            ->assertSee('New password')
            ->assertSee('Confirm new password')
            ->assertSee('Current password')
            ->assertSet('changingPassword', true);

        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
    }

    public function test_profile_rejects_mismatched_new_passwords(): void
    {
        $admin = $this->actingAsAdmin();

        Livewire::test(EditProfile::class)
            ->callAction(TestAction::make('startChangingPassword')->schemaComponent(true))
            ->fillForm([
                'name' => 'Admin',
                'surname' => 'User',
                'email' => $admin->email,
                'password' => 'new-password-1',
                'passwordConfirmation' => 'new-password-2',
                'currentPassword' => 'password',
            ])
            ->call('save')
            ->assertHasFormErrors(['password']);

        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
    }

    public function test_profile_saves_matching_new_password(): void
    {
        $admin = $this->actingAsAdmin();

        Livewire::test(EditProfile::class)
            ->callAction(TestAction::make('startChangingPassword')->schemaComponent(true))
            ->fillForm([
                'name' => 'Admin',
                'surname' => 'User',
                'email' => $admin->email,
                'password' => 'new-password-1',
                'passwordConfirmation' => 'new-password-1',
                'currentPassword' => 'password',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('changingPassword', false)
            ->assertSee('Change password')
            ->assertDontSee('New password');

        $this->assertTrue(Hash::check('new-password-1', $admin->fresh()->password));
    }

    public function test_customer_profile_uses_the_same_password_change_flow(): void
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create([
            'name' => 'Customer',
            'surname' => 'User',
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);
        Filament::setCurrentPanel(Filament::getPanel('customer'));
        $this->actingAs($customer);

        Livewire::test(EditProfile::class)
            ->assertOk()
            ->assertSee('Change password')
            ->assertDontSee('New password')
            ->callAction(TestAction::make('startChangingPassword')->schemaComponent(true))
            ->assertSee('New password')
            ->assertSee('Confirm new password');
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create([
            'name' => 'Admin',
            'surname' => 'User',
            'email' => 'admin-profile@example.com',
        ]);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
