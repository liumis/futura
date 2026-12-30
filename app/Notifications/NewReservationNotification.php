<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Notifications\Concerns\GatesByNotificationType;
use Illuminate\Notifications\Notification;

class NewReservationNotification extends Notification
{
    use GatesByNotificationType;

    public function __construct(
        public int $reservationId,
        public string $customerLabel,
        public string $totalFormatted,
        public string $statusLabel,
        public string $url,
    ) {}

    protected function notificationType(): NotificationType
    {
        return NotificationType::CustomerReservations;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => NotificationType::CustomerReservations->value,
            'title' => 'New reservation #'.$this->reservationId,
            'body' => 'Customer: '.$this->customerLabel
                .' · Total: '.$this->totalFormatted
                .' · Status: '.$this->statusLabel,
            'icon' => 'heroicon-o-bookmark',
            'color' => 'warning',
            'url' => $this->url,
            'link_label' => 'View reservations',
            'customer' => $this->customerLabel,
            'total' => $this->totalFormatted,
            'status' => $this->statusLabel,
            'reservation_id' => $this->reservationId,
        ];
    }
}
