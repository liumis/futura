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

        return $user->isManager() || $user->isAccountant();
    }

    /**
     * Leave payment amounts are for manager/accountant review only — not on the employee request UI.
     */
    public static function canViewLeavePaymentAmounts(?User $user = null): bool
    {
        return self::canSelectForOthers($user);
    }

    public static function currentEmployeeId(?User $user = null): ?int
    {
        $user ??= auth()->user();
        $id = $user?->employee?->getKey();

        return $id !== null ? (int) $id : null;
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
