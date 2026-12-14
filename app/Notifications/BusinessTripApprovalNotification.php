<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Notifications\Concerns\GatesByNotificationType;
use Illuminate\Notifications\Notification;

class BusinessTripApprovalNotification extends Notification
{
    use GatesByNotificationType;

    public function __construct(
        public int $businessTripRequestId,
        public string $summary,
        public string $url,
    ) {}

    protected function notificationType(): NotificationType
    {
        return NotificationType::Personal;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => NotificationType::Personal->value,
            'title' => 'Business trip awaiting your confirmation',
            'body' => $this->summary,
            'icon' => 'heroicon-o-paper-airplane',
            'color' => 'warning',
            'url' => $this->url,
            'link_label' => 'Open business trip',
            'business_trip_request_id' => $this->businessTripRequestId,
        ];
    }
}
