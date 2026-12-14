<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ConfirmedByReassignment
{
    /**
     * Tables whose Confirmed by column points at a user.
     *
     * @var list<string>
     */
    private const TABLES = [
        'leave_requests',
        'overtime_requests',
        'business_trip_requests',
    ];

    /**
     * Point every Confirmed by value that is Liudas Markevičius at Deividas Arman.
     */
    public static function reassignLiudasToGeneralManager(): int
    {
        if (! Schema::hasTable('users')) {
            return 0;
        }

        $fromIds = self::liudasIds();
        $toId = self::deividasId();

        if ($fromIds === [] || $toId === null) {
            return 0;
        }

        $updated = 0;

        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'confirmed_by')) {
                continue;
            }

            $updated += DB::table($table)
                ->whereIn('confirmed_by', $fromIds)
                ->update(['confirmed_by' => $toId]);
        }

        return $updated;
    }

    /**
     * @return list<int>
     */
    private static function liudasIds(): array
    {
        return User::withTrashed()
            ->get(['id', 'name', 'surname'])
            ->filter(fn (User $user): bool => self::fold((string) $user->name) === 'liudas'
                && str_starts_with(self::fold((string) $user->surname), 'markevic'))
            ->map(fn (User $user): int => (int) $user->getKey())
            ->values()
            ->all();
    }

    private static function deividasId(): ?int
    {
        $candidates = User::query()
            ->get(['id', 'name', 'surname', 'email'])
            ->filter(fn (User $user): bool => self::fold((string) $user->name) === 'deividas'
                && self::fold((string) $user->surname) === 'arman')
            ->values();

        if ($candidates->isEmpty()) {
            return null;
        }

        if ($candidates->count() === 1) {
            return (int) $candidates->first()->getKey();
        }

        $manager = self::generalManager();

        if ($manager === null) {
            return null;
        }

        if (filled($manager->user_id)) {
            $linked = $candidates->first(fn (User $user): bool => (int) $user->getKey() === (int) $manager->user_id);

            if ($linked instanceof User) {
                return (int) $linked->getKey();
            }
        }

        $emails = collect([$manager->email, $manager->company_email])
            ->map(fn (mixed $email): string => mb_strtolower(trim((string) $email)))
            ->filter()
            ->unique();

        $matched = $candidates->filter(
            fn (User $user): bool => $emails->contains(mb_strtolower(trim((string) $user->email))),
        );

        if ($matched->count() === 1) {
            return (int) $matched->first()->getKey();
        }

        return null;
    }

    private static function generalManager(): ?Employee
    {
        if (! Schema::hasTable('employees') || ! Schema::hasColumn('employees', 'is_general_manager')) {
            return null;
        }

        return Employee::query()
            ->where('is_general_manager', true)
            ->orderBy('id')
            ->get()
            ->first(fn (Employee $employee): bool => self::fold($employee->name) === 'deividas'
                && self::fold($employee->surname) === 'arman');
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
