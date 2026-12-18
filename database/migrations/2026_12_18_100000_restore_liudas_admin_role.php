<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Restore admin access for Liudas (IT) while Deividas keeps company admin ownership.
 */
return new class extends Migration
{
    public function up(): void
    {
        Role::findOrCreate(User::ROLE_ADMIN, 'web');

        $liudas = User::query()
            ->get(['id', 'name', 'surname', 'email'])
            ->first(function (User $user): bool {
                $email = mb_strtolower(trim((string) ($user->email ?? '')));
                $name = mb_strtolower(trim((string) $user->name));
                $surname = mb_strtolower(trim((string) $user->surname));

                return str_contains($email, 'liumis')
                    || ($name === 'liudas' && str_starts_with($surname, 'markevic'));
            });

        if (! $liudas instanceof User) {
            return;
        }

        if (! $liudas->hasRole(User::ROLE_ADMIN)) {
            $liudas->assignRole(User::ROLE_ADMIN);
        }
    }

    public function down(): void
    {
        // Keep admin; do not strip on rollback.
    }
};
