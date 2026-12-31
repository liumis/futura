<?php

namespace App\Notifications;

use App\Enums\SystemEmailType;
use App\Services\SystemMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ReservationCreatedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $reservationId,
        public string $reservationUrl,
        public string $totalFormatted,
        public ?string $expectedArrival = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return SystemMail::canSend(SystemEmailType::ReservationCreated) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = trim((string) ($notifiable->name ?? ''));
        $greeting = $name !== '' ? 'Hello '.$name.',' : 'Hello,';
        $from = SystemMail::defaultFrom();

        return (new MailMessage)
            ->from($from['address'], $from['name'])
            ->subject('Reservation #'.$this->reservationId.' received')
            ->greeting($greeting)
            ->line('We received your reservation and will hold the products for 7 calendar days once they are in stock.')
            ->line('Reservation #'.$this->reservationId.' · Total: '.$this->totalFormatted)
            ->line($this->expectedArrival !== null && $this->expectedArrival !== ''
                ? 'The products are out of stock and expected on '.$this->expectedArrival.'.'
                : 'The products are out of stock.')
            ->line('We will email you when the products are ready to confirm.')
            ->action('View reservation', $this->reservationUrl);
    }
}
