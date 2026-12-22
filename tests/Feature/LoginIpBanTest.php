<?php

namespace Tests\Feature;

use App\Enums\ActivityLogEvent;
use App\Filament\Admin\Auth\Login;
use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Filament\Admin\Resources\LoginIpBans\LoginIpBanResource;
use App\Filament\Customer\Auth\Login as CustomerLogin;
use App\Filament\Admin\Resources\LoginIpBans\Pages\ListLoginIpBans;
use App\Models\ActivityLog;
use App\Models\LoginIpBan;
use App\Models\User;
use App\Services\LoginIpBanService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LoginIpBanTest extends TestCase
{
    use RefreshDatabase;

    private const IP = '127.0.0.1';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (User::staffRoleNames() as $role) {
            Role::findOrCreate($role, 'web');
        }

        Role::findOrCreate(User::ROLE_EMPLOYEE, 'web');
        Role::findOrCreate(User::ROLE_PROJECT_MANAGER, 'web');
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_five_failed_logins_block_the_ip_and_a_correct_password_stays_blocked(): void
    {
        $user = $this->makeUserWithRole(User::ROLE_ADMIN, 'blocked-admin@example.com');

        $this->failLogin($user->email, 4);

        $this->assertFalse(app(LoginIpBanService::class)->isBanned(self::IP));
        $this->assertSame(4, LoginIpBan::query()->where('ip_address', self::IP)->value('failed_attempts'));

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'wrong-password',
            ])
            ->call('authenticate')
            ->assertNotified('This IP address is blocked');

        $ban = LoginIpBan::query()->where('ip_address', self::IP)->first();
        $this->assertNotNull($ban);
        $this->assertTrue($ban->isBlocked());
        $this->assertDatabaseHas('activity_logs', [
            'event_key' => ActivityLogEvent::AuthLoginIpBanned->value,
        ]);

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotified('This IP address is blocked');

        $this->assertGuest();
    }

    public function test_successful_login_resets_failed_attempts_before_the_ip_is_blocked(): void
    {
        $user = $this->makeUserWithRole(User::ROLE_MANAGER, 'reset-manager@example.com');

        $this->failLogin($user->email, 4);

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate');

        $this->assertAuthenticatedAs($user);
        $this->assertSame(0, LoginIpBan::query()->where('ip_address', self::IP)->value('failed_attempts'));
        $this->assertFalse(app(LoginIpBanService::class)->isBanned(self::IP));
    }

    public function test_staff_can_see_and_unblock_a_blocked_ip(): void
    {
        $blockedUser = $this->makeUserWithRole(User::ROLE_ACCOUNTANT, 'blocked-accountant@example.com');
        $this->failLogin($blockedUser->email, 5);

        $ban = LoginIpBan::query()->where('ip_address', self::IP)->firstOrFail();

        foreach ([User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_ACCOUNTANT] as $role) {
            $staff = $this->makeUserWithRole($role, $role.'-unblock@example.com');
            $this->actingAs($staff);

            $this->assertTrue(LoginIpBanResource::canViewAny());
            $this->assertSame('Banned IPs', LoginIpBanResource::getNavigationLabel());

            Livewire::test(ListLoginIpBans::class)
                ->assertOk()
                ->assertSee(self::IP)
                ->assertSee('Blocked');
        }

        $admin = User::query()->where('email', 'admin-unblock@example.com')->firstOrFail();
        $this->actingAs($admin);

        Livewire::test(ListLoginIpBans::class)
            ->callTableAction('unblock', $ban)
            ->assertNotified('IP unblocked');

        $ban->refresh();
        $this->assertFalse($ban->isBlocked());
        $this->assertSame($admin->getKey(), $ban->unblocked_by);
        $this->assertFalse(app(LoginIpBanService::class)->isBanned(self::IP));
        $this->assertTrue(ActivityLog::query()->where('event_key', ActivityLogEvent::AuthLoginIpUnblocked->value)->exists());

        auth()->logout();

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $blockedUser->email,
                'password' => 'password',
            ])
            ->call('authenticate');

        $this->assertAuthenticatedAs($blockedUser);
    }

    public function test_employee_and_project_manager_cannot_open_blocked_ips(): void
    {
        foreach ([User::ROLE_EMPLOYEE, User::ROLE_PROJECT_MANAGER] as $role) {
            $user = $this->makeUserWithRole($role, $role.'-no-unblock@example.com');
            $this->actingAs($user);

            $this->assertFalse($user->canUnblockLoginIps());
            $this->assertFalse(LoginIpBanResource::canViewAny());

            $this->get(LoginIpBanResource::getUrl('index'))->assertForbidden();
        }
    }

    public function test_customer_and_internal_failed_logins_share_one_ip_counter(): void
    {
        $customer = $this->makeUserWithRole(User::ROLE_CUSTOMER, 'customer-ban@example.com');
        $admin = $this->makeUserWithRole(User::ROLE_ADMIN, 'admin-ban@example.com');

        Filament::setCurrentPanel(Filament::getPanel('customer'));
        for ($i = 0; $i < 3; $i++) {
            Livewire::test(CustomerLogin::class)
                ->fillForm([
                    'email' => $customer->email,
                    'password' => 'wrong-password',
                ])
                ->call('authenticate');
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->failLogin($admin->email, 2);

        $ban = LoginIpBan::query()->where('ip_address', self::IP)->first();
        $this->assertNotNull($ban);
        $this->assertSame(5, $ban->failed_attempts);
        $this->assertTrue($ban->isBlocked());

        Filament::setCurrentPanel(Filament::getPanel('customer'));
        Livewire::test(CustomerLogin::class)
            ->fillForm([
                'email' => $customer->email,
                'password' => 'password',
            ])
            ->call('authenticate')
            ->assertNotified('This IP address is blocked');
    }

    public function test_failed_attempts_reset_after_five_minutes(): void
    {
        $user = $this->makeUserWithRole(User::ROLE_ADMIN, 'window-admin@example.com');

        $this->failLogin($user->email, 4);
        $this->assertSame(4, LoginIpBan::query()->where('ip_address', self::IP)->value('failed_attempts'));

        $this->travel(6)->minutes();

        $this->failLogin($user->email, 1);

        $ban = LoginIpBan::query()->where('ip_address', self::IP)->first();
        $this->assertNotNull($ban);
        $this->assertSame(1, $ban->failed_attempts);
        $this->assertFalse($ban->isBlocked());
    }

    public function test_logs_can_unblock_a_blocked_ip(): void
    {
        $admin = $this->makeUserWithRole(User::ROLE_ADMIN, 'logs-unblock-admin@example.com');
        $this->failLogin($admin->email, 5);

        $log = ActivityLog::query()
            ->where('event_key', ActivityLogEvent::AuthLoginIpBanned->value)
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->actingAs($admin);

        Livewire::test(ListActivityLogs::class)
            ->assertOk()
            ->assertTableActionVisible('unblockIp', $log)
            ->callTableAction('unblockIp', $log)
            ->assertNotified('IP unblocked');

        $this->assertFalse(app(LoginIpBanService::class)->isBanned(self::IP));
    }

    public function test_another_ip_can_still_sign_in_after_a_block(): void
    {
        $user = $this->makeUserWithRole(User::ROLE_ADMIN, 'other-ip@example.com');

        app(LoginIpBanService::class)->recordFailedAttempt('203.0.113.40', $user->email);
        app(LoginIpBanService::class)->recordFailedAttempt('203.0.113.40', $user->email);
        app(LoginIpBanService::class)->recordFailedAttempt('203.0.113.40', $user->email);
        app(LoginIpBanService::class)->recordFailedAttempt('203.0.113.40', $user->email);
        app(LoginIpBanService::class)->recordFailedAttempt('203.0.113.40', $user->email);

        $this->assertTrue(app(LoginIpBanService::class)->isBanned('203.0.113.40'));
        $this->assertFalse(app(LoginIpBanService::class)->isBanned(self::IP));

        Livewire::test(Login::class)
            ->fillForm([
                'email' => $user->email,
                'password' => 'password',
            ])
            ->call('authenticate');

        $this->assertAuthenticatedAs($user);
    }

    private function failLogin(string $email, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            Livewire::test(Login::class)
                ->fillForm([
                    'email' => $email,
                    'password' => 'wrong-password',
                ])
                ->call('authenticate');
        }

        $this->assertGuest();
    }

    public function test_banned_ips_appears_in_the_system_side_menu(): void
    {
        $admin = $this->makeUserWithRole(User::ROLE_ADMIN, 'menu-admin@example.com');
        $this->actingAs($admin);

        $this->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee('Banned IPs')
            ->assertSee('/blocked-ips', false);
    }

    public function test_custom_menu_keeps_banned_ips_visible_under_system(): void
    {
        $admin = $this->makeUserWithRole(User::ROLE_ADMIN, 'custom-menu-admin@example.com');

        $groupId = DB::table('navigation_groups')->insertGetId([
            'name' => 'Office',
            'sort' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('navigation_items')->insert([
            [
                'item_key' => 'resource:App\\Filament\\Admin\\Resources\\Users\\UserResource',
                'visible' => true,
                'sort' => 1,
                'custom_label' => null,
                'group_id' => $groupId,
                'is_landing' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'item_key' => 'resource:App\\Filament\\Admin\\Resources\\LoginIpBans\\LoginIpBanResource',
                'visible' => false,
                'sort' => 2,
                'custom_label' => null,
                'group_id' => $groupId,
                'is_landing' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $migration = require database_path('migrations/2026_12_22_112000_pin_banned_ips_in_system_navigation.php');
        $migration->up();

        $this->actingAs($admin);

        $this->get(Dashboard::getUrl())
            ->assertOk()
            ->assertSee('Banned IPs')
            ->assertSee('/blocked-ips', false);

        $this->assertDatabaseHas('navigation_items', [
            'item_key' => 'resource:App\\Filament\\Admin\\Resources\\LoginIpBans\\LoginIpBanResource',
            'visible' => true,
            'group_id' => $groupId,
            'custom_label' => 'Banned IPs',
        ]);
    }

    private function makeUserWithRole(string $role, string $email): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'is_active' => true,
        ]);
        $user->assignRole($role);

        return $user;
    }
}
