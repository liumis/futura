<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Notifications\Concerns\GatesByNotificationType;
use Illuminate\Notifications\Notification;

class OvertimeRequestConfirmationNotification extends Notification
{
    use GatesByNotificationType;

    public function __construct(
        public int $overtimeRequestId,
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
            'title' => 'Overtime request awaiting your confirmation',
            'body' => $this->summary,
            'icon' => 'heroicon-o-clock',
            'color' => 'warning',
            'url' => $this->url,
            'link_label' => 'Open overtime request',
            'overtime_request_id' => $this->overtimeRequestId,
        ];
    }
}
