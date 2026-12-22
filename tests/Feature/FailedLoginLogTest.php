<?php

namespace Tests\Feature;

use App\Enums\ActivityLogEvent;
use App\Filament\Admin\Auth\Login;
use App\Filament\Admin\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Filament\Customer\Auth\Login as CustomerLogin;
use App\Models\ActivityLog;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FailedLoginLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_login_log_shows_panel_and_reason_without_the_password(): void
    {
        Role::findOrCreate(User::ROLE_ADMIN, 'web');
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        $customer = User::factory()->create([
            'email' => 'debug-customer@example.com',
            'password' => 'correct-customer-secret',
            'is_active' => true,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);

        Filament::setCurrentPanel(Filament::getPanel('customer'));
        Livewire::test(CustomerLogin::class)
            ->fillForm([
                'email' => $customer->email,
                'password' => 'typed-wrong-secret',
            ])
            ->call('authenticate');

        $wrongPassword = ActivityLog::query()
            ->where('event_key', ActivityLogEvent::AuthLoginFailed->value)
            ->latest('id')
            ->first();

        $this->assertNotNull($wrongPassword);
        $this->assertSame('Failed customer login: debug-customer@example.com (wrong password)', $wrongPassword->description);
        $this->assertSame('customer', $wrongPassword->properties['panel'] ?? null);
        $this->assertSame('wrong password', $wrongPassword->properties['reason'] ?? null);
        $this->assertStringNotContainsString('typed-wrong-secret', (string) $wrongPassword->description);
        $this->assertStringNotContainsString('typed-wrong-secret', json_encode($wrongPassword->properties) ?: '');

        $admin = User::factory()->create(['email' => 'debug-logs-admin@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(ListActivityLogs::class)
            ->assertOk()
            ->assertSee('Customer')
            ->assertSee('Failed customer login: debug-customer@example.com (wrong password)');

        auth()->logout();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(Login::class)
            ->fillForm([
                'email' => $customer->email,
                'password' => 'correct-customer-secret',
            ])
            ->call('authenticate');

        $wrongPanel = ActivityLog::query()
            ->where('event_key', ActivityLogEvent::AuthLoginFailed->value)
            ->latest('id')
            ->first();

        $this->assertNotNull($wrongPanel);
        $this->assertSame(
            'Failed internal login: debug-customer@example.com (customer account cannot open internal)',
            $wrongPanel->description,
        );
        $this->assertSame('internal', $wrongPanel->properties['panel'] ?? null);
        $this->assertStringNotContainsString('correct-customer-secret', (string) $wrongPanel->description);
        $this->assertStringNotContainsString('correct-customer-secret', json_encode($wrongPanel->properties) ?: '');
    }
}
