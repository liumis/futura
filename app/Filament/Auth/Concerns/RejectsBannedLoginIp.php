<?php

namespace App\Filament\Auth\Concerns;

use App\Services\LoginIpBanService;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Notifications\Notification;

trait RejectsBannedLoginIp
{
    public function authenticate(): ?LoginResponse
    {
        if (app(LoginIpBanService::class)->isBanned(request()->ip())) {
            Notification::make()
                ->title('This IP address is blocked')
                ->body('Sign-in was blocked after too many failed attempts. Ask an administrator, manager, or accountant to unblock it.')
                ->danger()
                ->send();

            return null;
        }

        return parent::authenticate();
    }
}
