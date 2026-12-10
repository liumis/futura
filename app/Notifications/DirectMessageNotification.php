<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Notifications\Concerns\GatesByNotificationType;
use Illuminate\Notifications\Notification;

class DirectMessageNotification extends Notification
{
    use GatesByNotificationType;

    public function __construct(
        public string $title,
        public string $body,
        public int $senderId,
    ) {}

    protected function notificationType(): NotificationType
    {
        return NotificationType::Direct;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => NotificationType::Direct->value,
            'title' => $this->title,
            'body' => $this->body,
            'icon' => 'heroicon-o-chat-bubble-left-ellipsis',
            'color' => 'info',
            'url' => null,
            'sender_id' => $this->senderId,
        ];
    }
}
