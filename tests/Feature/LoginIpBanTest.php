<?php

namespace Tests\Feature;

use App\Enums\ActivityLogEvent;
use App\Filament\Admin\Auth\Login;
use App\Filament\Admin\Resources\LoginIpBans\LoginIpBanResource;
use App\Filament\Admin\Resources\LoginIpBans\Pages\ListLoginIpBans;
use App\Models\ActivityLog;
use App\Models\LoginIpBan;
use App\Models\User;
use App\Services\LoginIpBanService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_five_failed_logins_block_the_ip_and_a_correct_password_stays_blocked(): void
    {
        $user = $this->makeUserWithRole(User::ROLE_ADMIN, 'blocked-admin@example.com');

        $this->failLogin($user->email, 4);

        $this->assertFalse(app(LoginIpBanService::class)->isBanned(self::IP));
        $this->assertSame(4, LoginIpBan::query()->where('ip_address', self::IP)->value('failed_attempts'));

        $this->failLogin($user->email, 1);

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
