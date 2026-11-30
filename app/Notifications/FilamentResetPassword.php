<?php

namespace App\Notifications;

use App\Enums\SystemEmailType;
use App\Services\SystemMail;
use Filament\Auth\Notifications\ResetPassword as FilamentResetPasswordNotification;
use Illuminate\Notifications\Messages\MailMessage;

class FilamentResetPassword extends FilamentResetPasswordNotification
{
    /**
     * @param  mixed  $notifiable
     * @return array<int, string>
     */
    public function via($notifiable): array
    {
        return SystemMail::canSend(SystemEmailType::PasswordReset) ? ['mail'] : [];
    }

    /**
     * @param  mixed  $notifiable
     */
    public function toMail($notifiable): MailMessage
    {
        $expireMinutes = (int) config('auth.passwords.users.expire');
        $logoUrl = rtrim((string) config('app.url'), '/').'/images/logo.png';
        $appName = config('app.name');
        $from = SystemMail::defaultFrom();

        return (new MailMessage)
            ->from($from['address'], $from['name'])
            ->subject("Reset your {$appName} password")
            ->view('mail.password-reset', [
                'actionUrl' => $this->url,
                'userName' => $notifiable->name,
                'expireMinutes' => $expireMinutes,
                'logoUrl' => $logoUrl,
                'appName' => $appName,
            ])
            ->text('mail.password-reset-plain', [
                'actionUrl' => $this->url,
                'userName' => $notifiable->name,
                'expireMinutes' => $expireMinutes,
                'appName' => $appName,
            ]);
    }
}
