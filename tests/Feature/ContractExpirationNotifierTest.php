<?php

namespace Tests\Feature;

use App\Enums\EmployeeContractStatus;
use App\Enums\EmployeeStatus;
use App\Enums\NotificationType;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\User;
use App\Notifications\ContractExpirationNotification;
use App\Services\ContractExpirationNotifier;
use App\Services\InAppNotificationPreferences;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContractExpirationNotifierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([User::ROLE_ADMIN, User::ROLE_EMPLOYEE] as $role) {
            Role::findOrCreate($role, 'web');
        }

        InAppNotificationPreferences::clearCache();
        InAppNotificationPreferences::seedMissingDefaults();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_notifies_employee_and_responsible_one_month_before_valid_to(): void
    {
        Notification::fake();
        Mail::fake();

        Carbon::setTestNow(Carbon::parse('2026-03-15 08:00:00'));

        $admin = User::factory()->create(['email' => 'hr@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);

        $employeeUser = User::factory()->create(['email' => 'worker@example.com']);
        $employeeUser->assignRole(User::ROLE_EMPLOYEE);

        $employee = Employee::query()->create([
            'name' => 'Jonas',
            'surname' => 'Terminuotas',
            'email' => 'jonas@example.com',
            'user_id' => $employeeUser->getKey(),
            'working_time_percentage' => 100,
            'status' => EmployeeStatus::Active,
        ]);

        $contract = EmployeeContract::query()->create([
            'employee_id' => $employee->getKey(),
            'status' => EmployeeContractStatus::Signed,
            'sign_date' => '2025-04-15',
            'effective_date_from' => '2025-04-15',
            'valid_to' => '2026-04-15',
            'base_salary' => 1800,
        ]);

        $sent = ContractExpirationNotifier::run();

        $this->assertSame(2, $sent);

        Notification::assertSentTo(
            $employeeUser,
            ContractExpirationNotification::class,
            fn (ContractExpirationNotification $n): bool => $n->audience === 'employee'
                && $n->contractId === (int) $contract->getKey(),
        );

        Notification::assertSentTo(
            $admin,
            ContractExpirationNotification::class,
            fn (ContractExpirationNotification $n): bool => $n->audience === 'responsible'
                && $n->contractId === (int) $contract->getKey(),
        );

        $this->assertTrue(
            DB::table('employee_contract_expiration_notices')
                ->where('employee_contract_id', $contract->getKey())
                ->where('stage', 'one_month')
                ->exists(),
        );

        // Second run must not re-notify.
        $this->assertSame(0, ContractExpirationNotifier::run());
    }

    public function test_skips_open_ended_and_respects_notification_settings(): void
    {
        Notification::fake();

        Carbon::setTestNow(Carbon::parse('2026-03-15 08:00:00'));

        $admin = User::factory()->create([
            'email' => 'hr-off@example.com',
            'notification_overrides' => [
                NotificationType::ContractExpiration->value => false,
            ],
        ]);
        $admin->assignRole(User::ROLE_ADMIN);

        $employee = Employee::query()->create([
            'name' => 'Open',
            'surname' => 'Ended',
            'working_time_percentage' => 100,
            'status' => EmployeeStatus::Active,
        ]);

        EmployeeContract::query()->create([
            'employee_id' => $employee->getKey(),
            'status' => EmployeeContractStatus::Signed,
            'sign_date' => '2025-01-01',
            'effective_date_from' => '2025-01-01',
            'valid_to' => null,
            'base_salary' => 1800,
        ]);

        $fixedEmployeeUser = User::factory()->create(['email' => 'fixed@example.com']);
        $fixedEmployeeUser->assignRole(User::ROLE_EMPLOYEE);

        $fixedEmployee = Employee::query()->create([
            'name' => 'Fixed',
            'surname' => 'Worker',
            'user_id' => $fixedEmployeeUser->getKey(),
            'working_time_percentage' => 100,
            'status' => EmployeeStatus::Active,
        ]);

        EmployeeContract::query()->create([
            'employee_id' => $fixedEmployee->getKey(),
            'status' => EmployeeContractStatus::Signed,
            'sign_date' => '2025-04-15',
            'effective_date_from' => '2025-04-15',
            'valid_to' => '2026-04-15',
            'base_salary' => 1800,
        ]);

        $sent = ContractExpirationNotifier::run();

        $this->assertSame(1, $sent);
        Notification::assertSentTo($fixedEmployeeUser, ContractExpirationNotification::class);
        Notification::assertNotSentTo($admin, ContractExpirationNotification::class);
    }

    public function test_admin_role_default_includes_contract_expiration(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(User::ROLE_ADMIN);

        $this->assertTrue($admin->wantsNotification(NotificationType::ContractExpiration));
    }
}
