<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Notifications\Concerns\GatesByNotificationType;
use Illuminate\Notifications\Notification;

class LowStockNotification extends Notification
{
    use GatesByNotificationType;

    public function __construct(
        public int $colorCount,
    ) {}

    protected function notificationType(): NotificationType
    {
        return NotificationType::LowStock;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => NotificationType::LowStock->value,
            'title' => 'Low stock',
            'body' => $this->colorCount === 1
                ? '1 color is below its recommended stock.'
                : $this->colorCount.' colors are below their recommended stock.',
            'icon' => 'heroicon-o-exclamation-triangle',
            'color' => 'danger',
            'url' => route('filament.admin.pages.reports-low-stock'),
            'link_label' => 'View low stock report',
            'count' => $this->colorCount,
        ];
    }
}
