<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Notifications\Concerns\GatesByNotificationType;
use Illuminate\Notifications\Notification;

class RegularPaymentNotification extends Notification
{
    use GatesByNotificationType;

    public function __construct(
        public int $regularPaymentId,
        public int $periodId,
        public string $title,
        public string $body,
        public string $url,
    ) {}

    protected function notificationType(): NotificationType
    {
        return NotificationType::RegularPayment;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => NotificationType::RegularPayment->value,
            'title' => $this->title,
            'body' => $this->body,
            'icon' => 'heroicon-o-banknotes',
            'color' => 'warning',
            'url' => $this->url,
            'link_label' => 'Open regular payment',
            'regular_payment_id' => $this->regularPaymentId,
            'regular_payment_period_id' => $this->periodId,
        ];
    }
}
