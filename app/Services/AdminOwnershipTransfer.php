<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

/**
 * Company document ownership moves to Deividas (manager / GM).
 * System admin stays with Liudas (IT).
 */
final class AdminOwnershipTransfer
{
    /**
     * @return array{
     *     deividas_id: ?int,
     *     liudas_id: ?int,
     *     admin_granted: bool,
     *     admin_removed: bool,
     *     employee_linked: bool,
     *     authors: int,
     *     approvals: int,
     *     company_contact: bool,
     *     confirmed_by: int
     * }
     */
    public static function transferLiudasAdminToDeividas(): array
    {
        $result = [
            'deividas_id' => null,
            'liudas_id' => null,
            'admin_granted' => false,
            'admin_removed' => false,
            'employee_linked' => false,
            'authors' => 0,
            'approvals' => 0,
            'company_contact' => false,
            'confirmed_by' => 0,
        ];

        $deividas = self::deividas();
        $liudas = self::liudas();

        if (! $deividas instanceof User) {
            return $result;
        }

        $result['deividas_id'] = (int) $deividas->getKey();
        $result['liudas_id'] = $liudas instanceof User ? (int) $liudas->getKey() : null;

        Role::findOrCreate(User::ROLE_ADMIN, 'web');
        Role::findOrCreate(User::ROLE_MANAGER, 'web');

        if ($liudas instanceof User && ! $liudas->hasRole(User::ROLE_ADMIN)) {
            $liudas->assignRole(User::ROLE_ADMIN);
            $result['admin_granted'] = true;
        }

        if (! $deividas->hasRole(User::ROLE_MANAGER)) {
            $deividas->assignRole(User::ROLE_MANAGER);
        }

        if ($deividas->hasRole(User::ROLE_ADMIN)) {
            $deividas->removeRole(User::ROLE_ADMIN);
            $result['admin_removed'] = true;
        }

        $result['employee_linked'] = self::linkGeneralManagerEmployee($deividas);

        $result['authors'] = DocumentAuthorReassignment::toDeividasArman();
        $approvals = DocumentApproverReassignment::toDeividasArman();
        $result['approvals'] = (int) ($approvals['approvals'] ?? 0);
        $result['company_contact'] = (bool) ($approvals['company_contact'] ?? false);
        $result['confirmed_by'] = ConfirmedByReassignment::reassignLiudasToGeneralManager();

        return $result;
    }

    private static function linkGeneralManagerEmployee(User $deividas): bool
    {
        if (! Schema::hasTable('employees') || ! Schema::hasColumn('employees', 'is_general_manager')) {
            return false;
        }

        $employee = Employee::query()
            ->where('is_general_manager', true)
            ->orderBy('id')
            ->get()
            ->first(function (Employee $row): bool {
                $name = self::fold((string) $row->name);
                $surname = self::fold((string) $row->surname);

                return $name === 'deividas' && $surname === 'arman';
            });

        if (! $employee instanceof Employee) {
            $employee = Employee::query()
                ->where('is_general_manager', true)
                ->where(function ($query) use ($deividas): void {
                    $query->whereNull('user_id')
                        ->orWhere('user_id', $deividas->getKey());
                })
                ->orderBy('id')
                ->first();
        }

        if (! $employee instanceof Employee) {
            return false;
        }

        $changed = false;

        if ((int) ($employee->user_id ?? 0) !== (int) $deividas->getKey()) {
            $employee->forceFill(['user_id' => $deividas->getKey()])->save();
            $changed = true;
        }

        if (! (bool) $employee->is_general_manager) {
            $employee->forceFill(['is_general_manager' => true])->save();
            $changed = true;
        }

        // Ensure only one general manager flag for Deividas.
        DB::table('employees')
            ->where('is_general_manager', true)
            ->where('id', '!=', $employee->getKey())
            ->where(function ($query) use ($deividas): void {
                $query->where('user_id', $deividas->getKey())
                    ->orWhere(function ($inner): void {
                        $inner->whereRaw('LOWER(name) = ?', ['deividas'])
                            ->whereRaw('LOWER(surname) = ?', ['arman']);
                    });
            })
            ->update(['is_general_manager' => false]);

        return $changed;
    }

    private static function deividas(): ?User
    {
        return User::query()
            ->where('name', 'Deividas')
            ->where('surname', 'Arman')
            ->orderBy('id')
            ->first();
    }

    private static function liudas(): ?User
    {
        return User::query()
            ->get(['id', 'name', 'surname', 'email'])
            ->first(function (User $user): bool {
                $name = self::fold((string) $user->name);
                $surname = self::fold((string) $user->surname);
                $email = self::fold((string) ($user->email ?? ''));

                return ($name === 'liudas' && str_starts_with($surname, 'markevic'))
                    || str_contains($email, 'liumis');
            });
    }

    private static function fold(string $value): string
    {
        return strtr(mb_strtolower(trim($value)), [
            'ą' => 'a',
            'č' => 'c',
            'ę' => 'e',
            'ė' => 'e',
            'į' => 'i',
            'š' => 's',
            'ų' => 'u',
            'ū' => 'u',
            'ž' => 'z',
        ]);
    }
}
