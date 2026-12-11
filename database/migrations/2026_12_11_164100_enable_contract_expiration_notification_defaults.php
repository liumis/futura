<?php

use App\Enums\NotificationType;
use App\Models\User;
use App\Services\InAppNotificationPreferences;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        $enabledFor = [
            User::ROLE_ADMIN,
            User::ROLE_MANAGER,
            User::ROLE_ACCOUNTANT,
        ];

        $now = now();
        $type = NotificationType::ContractExpiration->value;

        foreach ($enabledFor as $roleName) {
            $role = Role::query()->where('guard_name', 'web')->where('name', $roleName)->first();
            if ($role === null) {
                continue;
            }

            $existing = DB::table('role_notification_defaults')
                ->where('role_id', $role->id)
                ->where('notification_type', $type)
                ->first();

            if ($existing === null) {
                DB::table('role_notification_defaults')->insert([
                    'role_id' => $role->id,
                    'notification_type' => $type,
                    'enabled' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                continue;
            }

            DB::table('role_notification_defaults')
                ->where('id', $existing->id)
                ->update([
                    'enabled' => true,
                    'updated_at' => $now,
                ]);
        }

        // Ensure other roles have an explicit (disabled) row for the new type.
        foreach ([User::ROLE_EMPLOYEE, User::ROLE_PROJECT_MANAGER] as $roleName) {
            $role = Role::query()->where('guard_name', 'web')->where('name', $roleName)->first();
            if ($role === null) {
                continue;
            }

            $exists = DB::table('role_notification_defaults')
                ->where('role_id', $role->id)
                ->where('notification_type', $type)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('role_notification_defaults')->insert([
                'role_id' => $role->id,
                'notification_type' => $type,
                'enabled' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        InAppNotificationPreferences::clearCache();
    }

    public function down(): void
    {
        // Keep rows; disabling again would undo intentional admin settings.
    }
};
