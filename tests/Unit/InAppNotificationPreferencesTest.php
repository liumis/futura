<?php

namespace Tests\Unit;

use App\Enums\NotificationType;
use App\Models\User;
use App\Services\InAppNotificationPreferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InAppNotificationPreferencesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_EMPLOYEE] as $role) {
            Role::findOrCreate($role, 'web');
        }

        InAppNotificationPreferences::clearCache();
        InAppNotificationPreferences::seedMissingDefaults();
    }

    public function test_admin_gets_customer_orders_from_role_default(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(User::ROLE_ADMIN);

        $this->assertTrue($admin->wantsNotification(NotificationType::CustomerOrders));
        $this->assertTrue($admin->wantsNotification(NotificationType::CustomerReservations));
        $this->assertTrue($admin->wantsNotification(NotificationType::LowStock));
        $this->assertTrue($admin->wantsNotification(NotificationType::Personal));
        $this->assertTrue($admin->wantsNotification(NotificationType::Direct));
        $this->assertTrue($admin->wantsNotification(NotificationType::ContractExpiration));
        $this->assertTrue($admin->wantsNotification(NotificationType::RegularPayment));
    }

    public function test_user_override_forces_off(): void
    {
        $admin = User::factory()->create([
            'notification_overrides' => [
                NotificationType::CustomerOrders->value => false,
            ],
        ]);
        $admin->assignRole(User::ROLE_ADMIN);

        $this->assertFalse($admin->wantsNotification(NotificationType::CustomerOrders));
        $this->assertTrue($admin->wantsNotification(NotificationType::LowStock));
    }

    public function test_user_override_forces_on_for_employee(): void
    {
        $employee = User::factory()->create([
            'notification_overrides' => [
                NotificationType::CustomerOrders->value => true,
            ],
        ]);
        $employee->assignRole(User::ROLE_EMPLOYEE);

        $this->assertTrue($employee->wantsNotification(NotificationType::CustomerOrders));
        $this->assertFalse($employee->fresh()->wantsNotification(NotificationType::LowStock));
    }

    public function test_customer_never_gets_staff_in_app_types(): void
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);

        $this->assertFalse($customer->wantsNotification(NotificationType::CustomerOrders));
        $this->assertFalse($customer->wantsNotification(NotificationType::Personal));
    }
}
