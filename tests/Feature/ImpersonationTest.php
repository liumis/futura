<?php

namespace Tests\Feature;

use App\Enums\ActivityLogEvent;
use App\Enums\EmployeeStatus;
use App\Filament\Admin\Resources\Employees\Pages\ListEmployees;
use App\Filament\Admin\Resources\Users\Pages\ListUsers;
use App\Http\Middleware\EnsureValidImpersonation;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\AdminHomepage;
use App\Services\Impersonation;
use Filament\Facades\Filament;
use Filament\Livewire\Topbar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Tests\TestCase;

class ImpersonationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_open_another_staff_account_and_the_journal_records_it(): void
    {
        [$admin, $staff] = $this->accounts();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ListUsers::class)
            ->filterTable('party_type', 'staff')
            ->assertTableActionVisible('impersonate', $staff)
            ->assertTableActionHidden('impersonate', $admin)
            ->callTableAction('impersonate', $staff)
            ->assertRedirect();

        $this->assertAuthenticatedAs($staff);
        $this->assertSame((int) $admin->getKey(), Impersonation::impersonatorId());
        $this->assertFalse(Impersonation::canImpersonate($admin));

        $started = ActivityLog::query()
            ->where('event_key', ActivityLogEvent::AuthImpersonationStarted->value)
            ->first();
        $this->assertNotNull($started);
        $this->assertSame((int) $admin->getKey(), (int) $started->user_id);
        $this->assertSame(User::class, $started->subject_type);
        $this->assertSame((int) $staff->getKey(), (int) $started->subject_id);
        $this->assertSame((int) $admin->getKey(), (int) ($started->properties['impersonator_id'] ?? 0));
        $this->assertSame($admin->email, $started->properties['impersonator_email'] ?? null);

        ActivityLogger::log('test.while_impersonating', 'Changed a record while viewing as staff.');

        $during = ActivityLog::query()->where('event_key', 'test.while_impersonating')->first();
        $this->assertNotNull($during);
        $this->assertSame((int) $staff->getKey(), (int) $during->user_id);
        $this->assertSame((int) $admin->getKey(), (int) ($during->properties['impersonator_id'] ?? 0));
        $this->assertSame($admin->displayName(), $during->properties['impersonator_name'] ?? null);

        $returned = Impersonation::stop();
        $this->assertInstanceOf(User::class, $returned);
        $this->assertTrue($returned->is($admin));
        $this->assertAuthenticatedAs($admin);
        $this->assertNull(Impersonation::impersonatorId());

        $stopped = ActivityLog::query()
            ->where('event_key', ActivityLogEvent::AuthImpersonationStopped->value)
            ->first();
        $this->assertNotNull($stopped);
        $this->assertSame((int) $admin->getKey(), (int) $stopped->user_id);
        $this->assertSame((int) $staff->getKey(), (int) $stopped->subject_id);
    }

    public function test_impersonation_survives_the_next_filament_request(): void
    {
        [$admin, $staff] = $this->accounts();
        $this->useDistinctPasswords($admin, $staff);

        $this->actingAs($admin)
            ->get(AdminHomepage::urlFor($admin))
            ->assertSuccessful();

        Impersonation::start($staff);

        $this->get(AdminHomepage::urlFor($staff))
            ->assertSuccessful();

        $this->assertAuthenticatedAs($staff);
        $this->assertSame((int) $admin->getKey(), Impersonation::impersonatorId());
    }

    public function test_log_in_as_from_the_user_menu_survives_the_redirect(): void
    {
        [$admin, $staff] = $this->accounts();
        $this->useDistinctPasswords($admin, $staff);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->actingAs($admin)
            ->get(AdminHomepage::urlFor($admin))
            ->assertSuccessful();

        Livewire::test(Topbar::class)
            ->assertActionVisible('impersonate')
            ->callAction('impersonate', data: [
                'user_id' => $staff->getKey(),
            ])
            ->assertRedirect();

        $this->get(AdminHomepage::urlFor($staff))
            ->assertSuccessful();

        $this->assertAuthenticatedAs($staff);
        $this->assertSame((int) $admin->getKey(), Impersonation::impersonatorId());
    }

    public function test_stop_route_returns_the_administrator(): void
    {
        [$admin, $staff] = $this->accounts();
        $this->useDistinctPasswords($admin, $staff);
        $this->actingAs($admin)
            ->get(AdminHomepage::urlFor($admin))
            ->assertSuccessful();
        Impersonation::start($staff);

        $this->post(route('impersonation.stop'), [
            '_token' => session()->token(),
        ])->assertRedirect();

        $this->get(AdminHomepage::urlFor($admin))
            ->assertSuccessful();

        $this->assertAuthenticatedAs($admin);
        $this->assertNull(session(Impersonation::SESSION_KEY));
    }

    public function test_stop_route_leaves_a_normal_session_unchanged(): void
    {
        [$admin] = $this->accounts();
        $this->actingAs($admin);

        $this->from('/users')->post(route('impersonation.stop'), [
            '_token' => session()->token(),
        ])->assertRedirect('/users');

        $this->assertAuthenticatedAs($admin);
        $this->assertFalse(
            ActivityLog::query()
                ->whereIn('event_key', [
                    ActivityLogEvent::AuthImpersonationStarted->value,
                    ActivityLogEvent::AuthImpersonationStopped->value,
                ])
                ->exists()
        );
    }

    public function test_a_non_admin_cannot_start_impersonation(): void
    {
        [$admin, $staff] = $this->accounts();

        $this->actingAs($staff);
        $this->assertFalse(Impersonation::canImpersonate($admin));
        $this->expectExceptionMessage('Only an administrator can log in as another user.');
        Impersonation::start($admin);
    }

    public function test_admin_cannot_impersonate_self_a_customer_or_an_inactive_user(): void
    {
        [$admin] = $this->accounts();
        $customer = User::factory()->create(['email' => 'buyer@example.com']);
        $customer->assignRole('customer');
        $inactive = User::factory()->create([
            'email' => 'left@example.com',
            'is_active' => false,
        ]);
        $inactive->assignRole('manager');

        $this->actingAs($admin);

        $this->assertFalse(Impersonation::canImpersonate($admin));
        $this->assertFalse(Impersonation::canImpersonate($customer));
        $this->assertFalse(Impersonation::canImpersonate($inactive));
    }

    public function test_a_second_impersonation_is_refused(): void
    {
        [$admin, $staff] = $this->accounts();
        $other = User::factory()->create([
            'name' => 'Other',
            'surname' => 'Staff',
            'email' => 'other-staff@example.com',
        ]);
        $other->assignRole('manager');

        $this->actingAs($admin);
        Impersonation::start($staff);

        $this->expectExceptionMessage('Return to your account first.');
        Impersonation::start($other);
    }

    public function test_invalid_administrator_session_is_ended(): void
    {
        [$admin, $staff] = $this->accounts();
        $this->actingAs($admin);
        Impersonation::start($staff);
        $admin->update(['is_active' => false]);

        $response = app(EnsureValidImpersonation::class)->handle(
            Request::create('/users', 'GET'),
            fn () => response('ok'),
        );

        $this->assertTrue($response->isRedirect());
        $this->assertGuest();
        $this->assertNull(session(Impersonation::SESSION_KEY));
        $this->assertTrue(
            ActivityLog::query()
                ->where('event_key', ActivityLogEvent::AuthImpersonationStopped->value)
                ->where('description', 'like', '%no longer valid%')
                ->exists()
        );
    }

    public function test_employee_login_matches_a_unique_staff_user_and_not_a_shared_name(): void
    {
        [$admin, $staff] = $this->accounts();
        $staff->update(['name' => 'Zaneta', 'surname' => 'Petraitiene', 'email' => 'zaneta@example.com']);

        $byAccount = Employee::query()->create([
            'name' => 'Someone',
            'surname' => 'Else',
            'status' => EmployeeStatus::Active,
            'user_id' => $staff->getKey(),
        ]);
        $byEmail = Employee::query()->create([
            'name' => 'Zaneta',
            'surname' => 'Different',
            'email' => 'Zaneta@Example.com',
            'status' => EmployeeStatus::Active,
        ]);
        $byName = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
        ]);
        User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'deividas@example.com',
        ])->assignRole('manager');

        $duplicate = Employee::query()->create([
            'name' => 'Jonas',
            'surname' => 'Jonaitis',
            'status' => EmployeeStatus::Active,
        ]);
        User::factory()->create(['name' => 'Jonas', 'surname' => 'Jonaitis', 'email' => 'jonas-a@example.com'])->assignRole('manager');
        User::factory()->create(['name' => 'Jonas', 'surname' => 'Jonaitis', 'email' => 'jonas-b@example.com'])->assignRole('manager');

        $this->assertTrue(Impersonation::userForEmployee($byAccount)?->is($staff));
        $this->assertTrue(Impersonation::userForEmployee($byEmail)?->is($staff));
        $this->assertSame('deividas@example.com', Impersonation::userForEmployee($byName)?->email);
        $this->assertNull(Impersonation::userForEmployee($duplicate));

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ListEmployees::class)
            ->assertTableActionDoesNotExist('impersonate');

        Livewire::test(Topbar::class)
            ->assertActionVisible('impersonate')
            ->callAction('impersonate', data: [
                'user_id' => $staff->getKey(),
            ])
            ->assertRedirect();

        $this->assertAuthenticatedAs($staff);
        $this->assertSame((int) $admin->getKey(), Impersonation::impersonatorId());
    }

    /**
     * @return array{0: User, 1: User}
     */
    private function accounts(): array
    {
        $admin = User::factory()->create([
            'name' => 'Admin',
            'surname' => 'User',
            'email' => 'admin@example.com',
        ]);
        $admin->assignRole('admin');

        $staff = User::factory()->create([
            'name' => 'Zaneta',
            'surname' => 'Staff',
            'email' => 'zaneta@example.com',
        ]);
        $staff->assignRole('manager');

        return [$admin, $staff];
    }

    private function useDistinctPasswords(User $admin, User $staff): void
    {
        $admin->forceFill(['password' => 'admin-secret-1'])->save();
        $staff->forceFill(['password' => 'staff-secret-2'])->save();
    }
}
