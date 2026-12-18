<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;

final class LeaveRequestEmployeeSelection
{
    public static function canSelectForOthers(?User $user = null): bool
    {
        $user ??= auth()->user();

        if ($user === null) {
            return false;
        }

        return $user->isAdmin() || $user->isManager() || $user->isAccountant();
    }

    /**
     * Who may see/change Confirmed by: admin, manager, accountant.
     * Everyone else still gets the company manager as default (hidden field).
     */
    public static function canChooseConfirmer(?User $user = null): bool
    {
        $user ??= auth()->user();

        if ($user === null) {
            return false;
        }

        return $user->isAdmin() || $user->isManager() || $user->isAccountant();
    }

    /**
     * Leave payment amounts / VDU calculation reports: admin, manager, accountant.
     */
    public static function canViewLeavePaymentAmounts(?User $user = null): bool
    {
        $user ??= auth()->user();

        if ($user === null) {
            return false;
        }

        return $user->isAdmin() || $user->isManager() || $user->isAccountant();
    }

    /**
     * Regenerate Prašymas / Įsakymas PDFs: admin and manager only.
     */
    public static function canRegenerateLeaveDocuments(?User $user = null): bool
    {
        $user ??= auth()->user();

        if ($user === null) {
            return false;
        }

        return $user->isAdmin() || $user->isManager();
    }

    public static function resolveConfirmerUserId(mixed $chosen, ?User $actor = null): ?int
    {
        $actor ??= auth()->user();

        if (! self::canChooseConfirmer($actor)) {
            return self::defaultConfirmerUserId() ?? ($actor?->getKey() !== null ? (int) $actor->getKey() : null);
        }

        $chosenId = (int) ($chosen ?? 0);
        if ($chosenId > 0 && User::query()->whereKey($chosenId)->exists()) {
            return $chosenId;
        }

        return self::defaultConfirmerUserId() ?? ($actor?->getKey() !== null ? (int) $actor->getKey() : null);
    }

    public static function currentEmployeeId(?User $user = null): ?int
    {
        $user ??= auth()->user();
        $id = $user?->employee?->getKey();

        return $id !== null ? (int) $id : null;
    }

    /**
     * Default leave confirmer: general manager (employee flag), else first active manager role user.
     */
    public static function defaultConfirmer(): ?User
    {
        $fromEmployees = Employee::query()
            ->where('is_general_manager', true)
            ->whereNotNull('user_id')
            ->with('user')
            ->orderBy('surname')
            ->orderBy('name')
            ->get();

        foreach ($fromEmployees as $employee) {
            $user = $employee->user;
            if ($user instanceof User && (bool) ($user->is_active ?? true)) {
                return $user;
            }
        }

        return User::query()
            ->role(User::ROLE_MANAGER)
            ->where('is_active', true)
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', User::ROLE_CUSTOMER))
            ->orderBy('id')
            ->first();
    }

    public static function defaultConfirmerUserId(): ?int
    {
        $user = self::defaultConfirmer();

        return $user instanceof User ? (int) $user->getKey() : null;
    }

    /**
     * Active admin / manager / accountant users (plus default GM confirmer if missing).
     *
     * @return array<int|string, string>
     */
    public static function confirmerOptions(): array
    {
        $users = User::query()
            ->where('is_active', true)
            ->role([
                User::ROLE_ADMIN,
                User::ROLE_MANAGER,
                User::ROLE_ACCOUNTANT,
            ])
            ->orderBy('name')
            ->orderBy('surname')
            ->get()
            ->unique(fn (User $user): int => (int) $user->getKey())
            ->values();

        $default = self::defaultConfirmer();
        if ($default instanceof User && ! $users->contains(
            fn (User $user): bool => (int) $user->getKey() === (int) $default->getKey(),
        )) {
            $users->prepend($default);
        }

        return $users
            ->mapWithKeys(fn (User $user): array => [
                $user->getKey() => $user->fullName() !== ''
                    ? $user->fullName()
                    : (string) ($user->email ?? $user->getKey()),
            ])
            ->all();
    }

    /**
     * Managers filling for someone else require that person's approval.
     */
    public static function shouldRequireSubjectApproval(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user?->isManager() ?? false;
    }

    public static function resolveEmployeeIdForSave(mixed $requestedEmployeeId, ?User $user = null): ?int
    {
        $user ??= auth()->user();
        $ownId = self::currentEmployeeId($user);
        $requested = (int) ($requestedEmployeeId ?? 0);

        if (! self::canSelectForOthers($user)) {
            return $ownId;
        }

        return $requested > 0 ? $requested : $ownId;
    }

    public static function subjectUserId(int $employeeId): ?int
    {
        if ($employeeId <= 0) {
            return null;
        }

        $userId = (int) (Employee::query()->whereKey($employeeId)->value('user_id') ?? 0);

        return $userId > 0 ? $userId : null;
    }

    public static function attachSubjectApprovalIfNeeded(LeaveRequest $leave, ?User $actor = null): void
    {
        $actor ??= auth()->user();

        if ($actor === null || ! self::shouldRequireSubjectApproval($actor)) {
            return;
        }

        $ownEmployeeId = self::currentEmployeeId($actor);
        $subjectEmployeeId = (int) ($leave->employee_id ?? 0);

        if ($subjectEmployeeId <= 0 || $subjectEmployeeId === (int) $ownEmployeeId) {
            return;
        }

        $subjectUserId = self::subjectUserId($subjectEmployeeId);

        if ($subjectUserId === null || $subjectUserId === (int) $actor->getKey()) {
            return;
        }

        if ($leave->extraApprovers()->where('users.id', $subjectUserId)->exists()) {
            return;
        }

        $leave->extraApprovers()->attach($subjectUserId);
    }
}
