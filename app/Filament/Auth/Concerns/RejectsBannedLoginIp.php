<?php

namespace App\Filament\Auth\Concerns;

use App\Services\LoginIpBanService;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

trait RejectsBannedLoginIp
{
    public function authenticate(): ?LoginResponse
    {
        if (app(LoginIpBanService::class)->isBanned(request()->ip())) {
            $this->notifyBlockedLoginIp();

            return null;
        }

        try {
            return parent::authenticate();
        } catch (ValidationException $exception) {
            if ($this->currentLoginIpIsBlocked()) {
                $this->notifyBlockedLoginIp();

                return null;
            }

            throw $exception;
        }
    }

    private function currentLoginIpIsBlocked(): bool
    {
        return app(LoginIpBanService::class)->isBanned(request()->ip());
    }

    private function notifyBlockedLoginIp(): void
    {
        Notification::make()
            ->title('This IP address is blocked')
            ->body('Sign-in was blocked after 5 failed attempts within 5 minutes. Ask an administrator, manager, or accountant to unblock it.')
            ->danger()
            ->send();
    }
}
