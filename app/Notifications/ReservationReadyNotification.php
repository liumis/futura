<?php

namespace App\Notifications;

use App\Enums\SystemEmailType;
use App\Services\SystemMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ReservationReadyNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $reservationId,
        public string $reservationUrl,
        public string $expiresAt,
        public string $totalFormatted,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return SystemMail::canSend(SystemEmailType::ReservationReady) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = trim((string) ($notifiable->name ?? ''));
        $greeting = $name !== '' ? 'Hello '.$name.',' : 'Hello,';
        $from = SystemMail::defaultFrom();

        return (new MailMessage)
            ->from($from['address'], $from['name'])
            ->subject('Reservation #'.$this->reservationId.' is ready to confirm')
            ->greeting($greeting)
            ->line('The products from your reservation are now in stock.')
            ->line('Reservation #'.$this->reservationId.' · Total: '.$this->totalFormatted)
            ->line('Please confirm by submitting a pending order before '.$this->expiresAt.'.')
            ->action('Confirm reservation', $this->reservationUrl)
            ->line('If you do not confirm within 48 working hours, the reservation will be cancelled.');
    }
}
