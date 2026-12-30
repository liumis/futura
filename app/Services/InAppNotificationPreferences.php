<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\RoleNotificationDefault;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;

class InAppNotificationPreferences
{
    private const CACHE_KEY = 'role_notification_defaults.map';

    /**
     * Staff roles that can receive in-app notification defaults (excludes customer).
     *
     * @return list<string>
     */
    public static function configurableRoleNames(): array
    {
        return [
            User::ROLE_ADMIN,
            User::ROLE_MANAGER,
            User::ROLE_ACCOUNTANT,
            User::ROLE_EMPLOYEE,
            User::ROLE_PROJECT_MANAGER,
        ];
    }

    /**
     * Built-in defaults used by migration and first-time seed.
     *
     * @return array<string, list<string>>
     */
    public static function builtInEnabledTypesByRole(): array
    {
        return [
            User::ROLE_ADMIN => [
                NotificationType::CustomerOrders->value,
                NotificationType::CustomerReservations->value,
                NotificationType::LowStock->value,
                NotificationType::Personal->value,
                NotificationType::Direct->value,
                NotificationType::ContractExpiration->value,
                NotificationType::RegularPayment->value,
            ],
            User::ROLE_MANAGER => [
                NotificationType::CustomerOrders->value,
                NotificationType::CustomerReservations->value,
                NotificationType::Personal->value,
                NotificationType::Direct->value,
                NotificationType::ContractExpiration->value,
                NotificationType::RegularPayment->value,
            ],
            User::ROLE_ACCOUNTANT => [
                NotificationType::Personal->value,
                NotificationType::Direct->value,
                NotificationType::ContractExpiration->value,
                NotificationType::RegularPayment->value,
            ],
            User::ROLE_EMPLOYEE => [
                NotificationType::Personal->value,
                NotificationType::Direct->value,
            ],
            User::ROLE_PROJECT_MANAGER => [
                NotificationType::Personal->value,
                NotificationType::Direct->value,
            ],
        ];
    }

    /**
     * Ensure configurable roles have default rows (safe for tests / new roles).
     */
    public static function seedMissingDefaults(): void
    {
        $roles = Role::query()
            ->where('guard_name', 'web')
            ->whereIn('name', self::configurableRoleNames())
            ->get(['id', 'name']);

        if ($roles->isEmpty()) {
            return;
        }

        $existing = RoleNotificationDefault::query()
            ->whereIn('role_id', $roles->pluck('id'))
            ->get(['role_id', 'notification_type'])
            ->map(fn (RoleNotificationDefault $row): string => (int) $row->role_id.'|'.(
                $row->notification_type instanceof NotificationType
                    ? $row->notification_type->value
                    : (string) $row->notification_type
            ))
            ->all();

        $existingLookup = array_fill_keys($existing, true);
        $builtIn = self::builtInEnabledTypesByRole();
        $now = now();
        $inserted = false;

        foreach ($roles as $role) {
            $enabledTypes = $builtIn[$role->name] ?? [NotificationType::Personal->value];

            foreach (NotificationType::cases() as $type) {
                $key = (int) $role->id.'|'.$type->value;
                if (isset($existingLookup[$key])) {
                    continue;
                }

                RoleNotificationDefault::query()->create([
                    'role_id' => $role->id,
                    'notification_type' => $type->value,
                    'enabled' => in_array($type->value, $enabledTypes, true),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $inserted = true;
            }
        }

        if ($inserted) {
            self::clearCache();
        }
    }

    /**
     * @return array<int, array<string, bool>> role_id => [type => enabled]
     */
    public static function roleDefaultsMap(): array
    {
        self::seedMissingDefaults();

        return Cache::remember(self::CACHE_KEY, 3600, function (): array {
            $map = [];

            foreach (RoleNotificationDefault::query()->get() as $row) {
                $type = $row->notification_type instanceof NotificationType
                    ? $row->notification_type->value
                    : (string) $row->notification_type;

                $map[(int) $row->role_id][$type] = (bool) $row->enabled;
            }

            return $map;
        });
    }

    public static function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Union of enabled types from the user's staff roles.
     *
     * @return array<string, bool> type => true for enabled
     */
    public static function roleDerivedEnabled(User $user): array
    {
        $map = self::roleDefaultsMap();
        $enabled = [];

        foreach ($user->roles as $role) {
            if (! $role instanceof Role) {
                continue;
            }

            if (! in_array($role->name, self::configurableRoleNames(), true)) {
                continue;
            }

            foreach ($map[(int) $role->id] ?? [] as $type => $on) {
                if ($on) {
                    $enabled[$type] = true;
                }
            }
        }

        return $enabled;
    }

    public static function userWants(User $user, NotificationType $type): bool
    {
        if ($user->hasRole(User::ROLE_CUSTOMER) && $user->roles->count() === 1) {
            return false;
        }

        $overrides = (array) ($user->notification_overrides ?? []);

        if (array_key_exists($type->value, $overrides)) {
            return (bool) $overrides[$type->value];
        }

        return (bool) (self::roleDerivedEnabled($user)[$type->value] ?? false);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, bool>|null
     */
    public static function normalizeOverrides(array $overrides): ?array
    {
        $clean = [];

        foreach (NotificationType::cases() as $type) {
            if (! array_key_exists($type->value, $overrides)) {
                continue;
            }

            $raw = $overrides[$type->value];

            if ($raw === null || $raw === '' || $raw === 'default') {
                continue;
            }

            if ($raw === true || $raw === 1 || $raw === '1' || $raw === 'on') {
                $clean[$type->value] = true;

                continue;
            }

            if ($raw === false || $raw === 0 || $raw === '0' || $raw === 'off') {
                $clean[$type->value] = false;
            }
        }

        return $clean === [] ? null : $clean;
    }

    /**
     * Expand stored overrides into form select values (default|on|off).
     *
     * @param  array<string, mixed>|null  $overrides
     * @return array<string, string>
     */
    public static function formStateFromOverrides(?array $overrides): array
    {
        $state = [];

        foreach (NotificationType::cases() as $type) {
            $key = 'notification_override_'.$type->value;
            if (! is_array($overrides) || ! array_key_exists($type->value, $overrides)) {
                $state[$key] = 'default';

                continue;
            }

            $state[$key] = (bool) $overrides[$type->value] ? 'on' : 'off';
        }

        return $state;
    }

    /**
     * Compress form select values into notification_overrides JSON.
     *
     * @param  array<string, mixed>  $data
     * @return array{overrides: ?array<string, bool>, data: array<string, mixed>}
     */
    public static function extractOverridesFromFormData(array $data): array
    {
        $raw = [];

        foreach (NotificationType::cases() as $type) {
            $key = 'notification_override_'.$type->value;
            if (array_key_exists($key, $data)) {
                $raw[$type->value] = $data[$key];
            }
            unset($data[$key]);
        }

        unset($data['notification_overrides'], $data['notification_types']);

        return [
            'overrides' => self::normalizeOverrides($raw),
            'data' => $data,
        ];
    }

    /**
     * @param  array<int, array<string, bool>>  $matrix role_id => [type => enabled]
     */
    public static function syncRoleDefaults(array $matrix): void
    {
        $roleIds = Role::query()
            ->where('guard_name', 'web')
            ->whereIn('name', self::configurableRoleNames())
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach ($roleIds as $roleId) {
            foreach (NotificationType::cases() as $type) {
                RoleNotificationDefault::query()->updateOrCreate(
                    [
                        'role_id' => $roleId,
                        'notification_type' => $type->value,
                    ],
                    [
                        'enabled' => (bool) ($matrix[$roleId][$type->value] ?? false),
                    ],
                );
            }
        }

        self::clearCache();
    }

    /**
     * @return Collection<int, Role>
     */
    public static function configurableRoles(): Collection
    {
        $order = array_flip(self::configurableRoleNames());

        return Role::query()
            ->where('guard_name', 'web')
            ->whereIn('name', self::configurableRoleNames())
            ->get()
            ->sortBy(fn (Role $role): int => $order[$role->name] ?? 999)
            ->values();
    }
}
