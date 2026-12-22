<?php

namespace App\Services;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Throwable;

class UserLoginSnapshot
{
    public const VERSION = 1;

    /**
     * @return array<string, mixed>
     */
    public static function export(User $user): array
    {
        $fresh = User::withTrashed()->with('roles')->find($user->getKey());

        if (! $fresh instanceof User) {
            throw new RuntimeException('User not found.');
        }

        $hash = (string) $fresh->getAuthPassword();
        $email = (string) $fresh->email;
        $info = password_get_info($hash);

        return [
            'version' => self::VERSION,
            'exported_at' => now()->utc()->toIso8601String(),
            'user' => [
                'id' => $fresh->getKey(),
                'email' => $email,
                'email_hex' => bin2hex($email),
                'email_length' => strlen($email),
                'name' => $fresh->name,
                'surname' => $fresh->surname,
                'is_active' => (bool) $fresh->is_active,
                'deleted_at' => self::utcStamp($fresh->deleted_at),
                'password_changed_at' => self::utcStamp($fresh->password_changed_at),
                'last_login_at' => self::utcStamp($fresh->last_login_at),
                'roles' => $fresh->getRoleNames()->map(fn (mixed $name): string => (string) $name)->values()->all(),
                'password_hash' => $hash,
                'password_algo' => $info['algoName'],
                'password_hash_length' => strlen($hash),
                'password_is_hashed' => Hash::isHashed($hash),
                'can_access_customer' => self::canAccess($fresh, 'customer'),
                'can_access_internal' => self::canAccess($fresh, 'admin'),
            ],
        ];
    }

    public static function filename(User $user): string
    {
        return 'user-'.$user->getKey().'-login-snapshot.json';
    }

    /**
     * @return array<string, mixed>
     */
    public static function readFile(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('Snapshot file not found.');
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (! is_array($decoded)) {
            throw new RuntimeException('Snapshot file is not valid JSON.');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array{user: User, created: bool, backup_path: string|null}
     */
    public static function importLocal(array $snapshot): array
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Login snapshot import is only allowed locally.');
        }

        $payload = self::validatedUserPayload($snapshot);
        $email = $payload['email'];
        $existing = User::withTrashed()->where('email', $email)->first();
        $backupPath = null;

        if ($existing instanceof User) {
            $backupPath = self::writeBackup($existing);
        }

        $userId = $existing instanceof User
            ? (int) $existing->getKey()
            : self::insertLocalUser($payload);

        DB::table('users')->where('id', $userId)->update([
            'name' => $payload['name'],
            'surname' => $payload['surname'],
            'email' => $email,
            'password' => $payload['password_hash'],
            'is_active' => $payload['is_active'],
            'deleted_at' => $payload['deleted_at'],
            'password_changed_at' => $payload['password_changed_at'],
            'last_login_at' => $payload['last_login_at'],
            'updated_at' => now(),
        ]);

        $user = User::withTrashed()->find($userId);

        if (! $user instanceof User) {
            throw new RuntimeException('Imported user could not be loaded.');
        }

        self::syncRoles($user, $payload['roles']);

        return [
            'user' => $user->fresh(['roles']) ?? $user,
            'created' => ! $existing instanceof User,
            'backup_path' => $backupPath,
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array{
     *     email: string,
     *     name: string|null,
     *     surname: string|null,
     *     password_hash: string,
     *     is_active: bool,
     *     deleted_at: string|null,
     *     password_changed_at: string|null,
     *     last_login_at: string|null,
     *     roles: list<string>
     * }
     */
    private static function validatedUserPayload(array $snapshot): array
    {
        if ((int) ($snapshot['version'] ?? 0) !== self::VERSION) {
            throw new RuntimeException('Unsupported snapshot version.');
        }

        $user = $snapshot['user'] ?? null;

        if (! is_array($user)) {
            throw new RuntimeException('Snapshot is missing the user record.');
        }

        $email = $user['email'] ?? null;
        $hash = $user['password_hash'] ?? null;

        if (! is_string($email) || $email === '' || ! is_string($hash) || $hash === '') {
            throw new RuntimeException('Snapshot is missing the email or password hash.');
        }

        $roles = [];
        foreach ((array) ($user['roles'] ?? []) as $role) {
            if (is_string($role) && $role !== '') {
                $roles[] = $role;
            }
        }

        return [
            'email' => $email,
            'name' => is_string($user['name'] ?? null) ? $user['name'] : null,
            'surname' => is_string($user['surname'] ?? null) ? $user['surname'] : null,
            'password_hash' => $hash,
            'is_active' => (bool) ($user['is_active'] ?? true),
            'deleted_at' => self::nullableTimestamp($user['deleted_at'] ?? null),
            'password_changed_at' => self::nullableTimestamp($user['password_changed_at'] ?? null),
            'last_login_at' => self::nullableTimestamp($user['last_login_at'] ?? null),
            'roles' => array_values(array_unique($roles)),
        ];
    }

    /**
     * @param  array{
     *     email: string,
     *     name: string|null,
     *     surname: string|null,
     *     password_hash: string,
     *     is_active: bool,
     *     deleted_at: string|null,
     *     password_changed_at: string|null,
     *     last_login_at: string|null,
     *     roles: list<string>
     * }  $payload
     */
    private static function insertLocalUser(array $payload): int
    {
        return (int) DB::table('users')->insertGetId([
            'name' => $payload['name'] ?: $payload['email'],
            'surname' => $payload['surname'],
            'email' => $payload['email'],
            'password' => $payload['password_hash'],
            'is_active' => $payload['is_active'],
            'deleted_at' => $payload['deleted_at'],
            'password_changed_at' => $payload['password_changed_at'],
            'last_login_at' => $payload['last_login_at'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<string>  $roles
     */
    private static function syncRoles(User $user, array $roles): void
    {
        $roleIds = [];

        foreach ($roles as $roleName) {
            $roleIds[] = Role::findOrCreate($roleName, 'web')->getKey();
        }

        $user->roles()->sync($roleIds);
        $user->unsetRelation('roles');
    }

    private static function writeBackup(User $user): string
    {
        $directory = storage_path('app/private/user-login-snapshots');
        File::ensureDirectoryExists($directory);

        $path = $directory.DIRECTORY_SEPARATOR.'local-before-import-'.$user->getKey().'-'.now()->format('Ymd-His').'.json';
        File::put($path, json_encode(self::export($user), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $path;
    }

    private static function nullableTimestamp(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }

    private static function utcStamp(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! $value instanceof \DateTimeInterface && ! is_string($value)) {
            return null;
        }

        return Carbon::parse($value)->utc()->toIso8601String();
    }

    private static function canAccess(User $user, string $panelId): ?bool
    {
        try {
            return $user->canAccessPanel(Filament::getPanel($panelId));
        } catch (Throwable) {
            return null;
        }
    }
}
