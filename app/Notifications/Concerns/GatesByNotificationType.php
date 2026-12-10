<?php

namespace App\Notifications\Concerns;

use App\Enums\NotificationType;
use App\Models\User;

trait GatesByNotificationType
{
    abstract protected function notificationType(): NotificationType;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        if ($notifiable instanceof User && ! $notifiable->wantsNotification($this->notificationType())) {
            return [];
        }

        return ['database'];
    }
}
