<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;

/**
 * Roles: Liudas = admin (IT), Deividas = manager (company GM) — not admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        Role::findOrCreate(User::ROLE_ADMIN, 'web');
        Role::findOrCreate(User::ROLE_MANAGER, 'web');

        $liudas = User::query()
            ->get(['id', 'name', 'surname', 'email'])
            ->first(function (User $user): bool {
                $email = mb_strtolower(trim((string) ($user->email ?? '')));
                $name = mb_strtolower(trim((string) $user->name));
                $surname = mb_strtolower(trim((string) $user->surname));

                return str_contains($email, 'liumis')
                    || ($name === 'liudas' && str_starts_with($surname, 'markevic'));
            });

        $deividas = User::query()
            ->where('name', 'Deividas')
            ->where('surname', 'Arman')
            ->orderBy('id')
            ->first();

        if ($liudas instanceof User && ! $liudas->hasRole(User::ROLE_ADMIN)) {
            $liudas->assignRole(User::ROLE_ADMIN);
        }

        if ($deividas instanceof User) {
            if (! $deividas->hasRole(User::ROLE_MANAGER)) {
                $deividas->assignRole(User::ROLE_MANAGER);
            }

            if ($deividas->hasRole(User::ROLE_ADMIN)) {
                $deividas->removeRole(User::ROLE_ADMIN);
            }
        }
    }

    public function down(): void
    {
        // Role assignment is intentional; not reversed automatically.
    }
};
