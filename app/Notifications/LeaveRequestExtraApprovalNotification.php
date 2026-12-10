<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Notifications\Concerns\GatesByNotificationType;
use Illuminate\Notifications\Notification;

class LeaveRequestExtraApprovalNotification extends Notification
{
    use GatesByNotificationType;

    public function __construct(
        public int $leaveRequestId,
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
            'title' => 'Leave request awaiting your extra approval',
            'body' => $this->summary,
            'icon' => 'heroicon-o-user-plus',
            'color' => 'warning',
            'url' => $this->url,
            'link_label' => 'Open leave request',
            'leave_request_id' => $this->leaveRequestId,
        ];
    }
}
