<?php

namespace App\Filament\Admin\Auth;

use App\Filament\Auth\Concerns\RejectsBannedLoginIp;
use App\Services\AdminHomepage;
use Filament\Auth\Pages\Login as BaseLogin;
use Illuminate\Contracts\Support\Htmlable;

class Login extends BaseLogin
{
    use RejectsBannedLoginIp;

    protected function getRedirectUrl(): ?string
    {
        return AdminHomepage::urlFor(auth()->user());
    }

    public function getHeading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getHeading();
        }

        // Wordmark on the login card is enough — "Sign in" is redundant.
        return null;
    }
}
