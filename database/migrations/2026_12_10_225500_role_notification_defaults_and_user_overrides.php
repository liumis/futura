<?php

use App\Enums\NotificationType;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Default in-app types per staff role (customer has none).
     *
     * @return array<string, list<string>>
     */
    private function roleDefaults(): array
    {
        $all = [
            NotificationType::CustomerOrders->value,
            NotificationType::LowStock->value,
            NotificationType::Personal->value,
            NotificationType::Direct->value,
            NotificationType::ContractExpiration->value,
        ];

        return [
            User::ROLE_ADMIN => $all,
            User::ROLE_MANAGER => [
                NotificationType::CustomerOrders->value,
                NotificationType::Personal->value,
                NotificationType::Direct->value,
                NotificationType::ContractExpiration->value,
            ],
            User::ROLE_ACCOUNTANT => [
                NotificationType::Personal->value,
                NotificationType::Direct->value,
                NotificationType::ContractExpiration->value,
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

    public function up(): void
    {
        Schema::create('role_notification_defaults', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->string('notification_type');
            $table->boolean('enabled')->default(true);
            $table->timestamps();

            $table->unique(['role_id', 'notification_type'], 'role_notification_defaults_unique');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->json('notification_overrides')->nullable()->after('notification_types');
        });

        $now = now();
        $roles = DB::table('roles')->where('guard_name', 'web')->get(['id', 'name']);
        $roleIdByName = $roles->pluck('id', 'name');

        foreach ($this->roleDefaults() as $roleName => $enabledTypes) {
            $roleId = $roleIdByName[$roleName] ?? null;
            if ($roleId === null) {
                continue;
            }

            foreach (NotificationType::cases() as $type) {
                DB::table('role_notification_defaults')->insert([
                    'role_id' => $roleId,
                    'notification_type' => $type->value,
                    'enabled' => in_array($type->value, $enabledTypes, true),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $users = DB::table('users')
            ->select(['id', 'notification_types'])
            ->orderBy('id')
            ->get();

        foreach ($users as $user) {
            $roleNames = DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('model_has_roles.model_type', User::class)
                ->where('model_has_roles.model_id', $user->id)
                ->where('roles.guard_name', 'web')
                ->pluck('roles.name')
                ->all();

            if ($roleNames === [] || in_array(User::ROLE_CUSTOMER, $roleNames, true)) {
                continue;
            }

            $roleDerived = [];
            foreach ($roleNames as $roleName) {
                foreach ($this->roleDefaults()[$roleName] ?? [] as $type) {
                    $roleDerived[$type] = true;
                }
            }

            $legacy = json_decode((string) ($user->notification_types ?? 'null'), true);
            $legacyEnabled = is_array($legacy)
                ? array_values(array_filter($legacy, fn ($v): bool => is_string($v) && $v !== ''))
                : [];

            $overrides = [];
            foreach (NotificationType::cases() as $type) {
                $fromRole = (bool) ($roleDerived[$type->value] ?? false);
                $fromLegacy = in_array($type->value, $legacyEnabled, true);
                if ($fromLegacy !== $fromRole) {
                    $overrides[$type->value] = $fromLegacy;
                }
            }

            DB::table('users')->where('id', $user->id)->update([
                'notification_overrides' => $overrides === [] ? null : json_encode($overrides),
            ]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('notification_types');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('notification_types')->nullable()->after('company_vat');
        });

        $users = DB::table('users')->select(['id', 'notification_overrides'])->orderBy('id')->get();

        foreach ($users as $user) {
            $overrides = json_decode((string) ($user->notification_overrides ?? 'null'), true);
            if (! is_array($overrides)) {
                $overrides = [];
            }

            $roleIds = DB::table('model_has_roles')
                ->where('model_type', User::class)
                ->where('model_id', $user->id)
                ->pluck('role_id')
                ->all();

            $enabledFromRoles = DB::table('role_notification_defaults')
                ->whereIn('role_id', $roleIds)
                ->where('enabled', true)
                ->pluck('notification_type')
                ->unique()
                ->values()
                ->all();

            $types = [];
            foreach (NotificationType::cases() as $type) {
                $value = array_key_exists($type->value, $overrides)
                    ? (bool) $overrides[$type->value]
                    : in_array($type->value, $enabledFromRoles, true);
                if ($value) {
                    $types[] = $type->value;
                }
            }

            DB::table('users')->where('id', $user->id)->update([
                'notification_types' => $types === [] ? null : json_encode($types),
            ]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('notification_overrides');
        });

        Schema::dropIfExists('role_notification_defaults');
    }
};
