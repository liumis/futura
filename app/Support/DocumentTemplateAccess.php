<?php

namespace App\Support;

use App\Models\User;

final class DocumentTemplateAccess
{
    public static function canManage(?User $user = null): bool
    {
        $user ??= auth()->user();

        if ($user === null) {
            return false;
        }

        return $user->isAdmin() || $user->isManager() || $user->isAccountant();
    }
}
