<?php

namespace App\Notifications;

use App\Enums\SystemEmailType;
use App\Services\SystemMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ReservationCancelledNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $reservationId,
        public string $totalFormatted,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return SystemMail::canSend(SystemEmailType::ReservationCancelled) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = trim((string) ($notifiable->name ?? ''));
        $greeting = $name !== '' ? 'Hello '.$name.',' : 'Hello,';
        $from = SystemMail::defaultFrom();

        return (new MailMessage)
            ->from($from['address'], $from['name'])
            ->subject('Reservation #'.$this->reservationId.' was cancelled')
            ->greeting($greeting)
            ->line('Reservation #'.$this->reservationId.' was cancelled.')
            ->line('Total: '.$this->totalFormatted)
            ->line('The reserved products are available to order again.');
    }
}
