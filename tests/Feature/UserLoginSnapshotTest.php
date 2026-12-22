<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Customers\Pages\EditCustomer;
use App\Filament\Admin\Resources\Users\Pages\EditUser;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\UserLoginSnapshot;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserLoginSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([User::ROLE_ADMIN, User::ROLE_MANAGER, User::ROLE_CUSTOMER] as $role) {
            Role::findOrCreate($role, 'web');
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_admin_can_export_a_login_snapshot_without_logging_the_hash(): void
    {
        $admin = User::factory()->create(['email' => 'snapshot-admin@example.com']);
        $admin->assignRole(User::ROLE_ADMIN);

        $customer = User::factory()->create([
            'email' => 'snapshot-customer@example.com',
            'password' => 'snapshot-secret-password',
            'is_active' => true,
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);
        $hash = (string) $customer->fresh()->getAuthPassword();

        $this->actingAs($admin);

        Livewire::test(EditUser::class, ['record' => $customer->getKey()])
            ->assertActionVisible('exportLoginSnapshot')
            ->callAction('exportLoginSnapshot')
            ->assertFileDownloaded(UserLoginSnapshot::filename($customer));

        Livewire::test(EditCustomer::class, ['record' => $customer->getKey()])
            ->assertActionVisible('exportLoginSnapshot');

        $snapshot = UserLoginSnapshot::export($customer);
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);

        $this->assertSame($hash, $snapshot['user']['password_hash']);
        $this->assertSame('bcrypt', $snapshot['user']['password_algo']);
        $this->assertTrue($snapshot['user']['can_access_customer']);
        $this->assertFalse($snapshot['user']['can_access_internal']);
        $this->assertStringNotContainsString('snapshot-secret-password', $encoded);

        $log = ActivityLog::query()
            ->where('description', 'Report downloaded: User login snapshot (json)')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertStringNotContainsString($hash, (string) $log->description);
        $this->assertStringNotContainsString($hash, json_encode($log->properties, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('snapshot-secret-password', json_encode($log->properties, JSON_THROW_ON_ERROR));
    }

    public function test_manager_cannot_see_the_login_snapshot_export(): void
    {
        $manager = User::factory()->create(['email' => 'snapshot-manager@example.com']);
        $manager->assignRole(User::ROLE_MANAGER);

        $customer = User::factory()->create(['email' => 'snapshot-managed-customer@example.com']);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $this->actingAs($manager);

        Livewire::test(EditUser::class, ['record' => $customer->getKey()])
            ->assertActionHidden('exportLoginSnapshot');
    }

    public function test_local_import_restores_the_exported_password_hash(): void
    {
        $source = User::factory()->create([
            'email' => 'snapshot-import@example.com',
            'password' => 'imported-login-password',
            'is_active' => true,
        ]);
        $source->assignRole(User::ROLE_CUSTOMER);

        $path = storage_path('app/private/user-login-snapshots/test-import.json');
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, json_encode(UserLoginSnapshot::export($source), JSON_THROW_ON_ERROR));

        $source->forceFill(['password' => 'changed-after-export'])->save();
        $this->assertFalse(Hash::check('imported-login-password', (string) $source->fresh()->getAuthPassword()));

        $this->artisan('app:import-user-login-snapshot', ['path' => $path])
            ->expectsOutputToContain('Imported login snapshot for snapshot-import@example.com')
            ->expectsOutputToContain('Hash algorithm: bcrypt')
            ->doesntExpectOutputToContain((string) json_decode((string) file_get_contents($path), true)['user']['password_hash'])
            ->assertSuccessful();

        $imported = User::query()->where('email', 'snapshot-import@example.com')->first();

        $this->assertNotNull($imported);
        $this->assertTrue(Hash::check('imported-login-password', (string) $imported->getAuthPassword()));
        $this->assertTrue($imported->hasRole(User::ROLE_CUSTOMER));

        @unlink($path);
        foreach (glob(storage_path('app/private/user-login-snapshots/local-before-import-'.$imported->getKey().'-*.json')) ?: [] as $backup) {
            @unlink($backup);
        }
    }

    public function test_login_snapshot_import_is_rejected_outside_local_and_testing(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        try {
            UserLoginSnapshot::importLocal([
                'version' => 1,
                'user' => [
                    'email' => 'blocked-import@example.com',
                    'password_hash' => Hash::make('unused-password'),
                    'roles' => [User::ROLE_CUSTOMER],
                ],
            ]);
            $this->fail('Production import should be rejected.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Login snapshot import is only allowed locally.', $exception->getMessage());
        } finally {
            $this->app->detectEnvironment(fn (): string => 'testing');
        }
    }
}
