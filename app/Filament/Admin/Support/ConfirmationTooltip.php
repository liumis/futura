<?php

namespace App\Filament\Admin\Support;

use App\Models\User;
use Illuminate\Support\Carbon;

final class ConfirmationTooltip
{
    public static function text(?User $user, mixed $confirmedAt): ?string
    {
        $name = $user instanceof User ? trim($user->displayName()) : '';
        $name = $name !== '' ? $name : null;

        $at = null;
        if ($confirmedAt !== null && $confirmedAt !== '') {
            $at = Carbon::parse($confirmedAt)->timezone((string) config('app.display_timezone'))->format('Y-m-d H:i');
        }

        if ($at !== null && $name !== null) {
            return 'Confirmed '.$at.' by '.$name;
        }

        if ($at !== null) {
            return 'Confirmed '.$at;
        }

        if ($name !== null) {
            return 'Confirmed by '.$name;
        }

        return null;
    }
}
