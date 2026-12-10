<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Notifications\Concerns\GatesByNotificationType;
use Illuminate\Notifications\Notification;

class DividendPaymentReportApprovalNotification extends Notification
{
    use GatesByNotificationType;

    public function __construct(
        public int $reportId,
        public string $reportName,
        public string $url,
    ) {
    }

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
            'title' => 'Dividend report awaiting confirmation',
            'body' => $this->reportName,
            'icon' => 'heroicon-o-document-check',
            'color' => 'warning',
            'url' => $this->url,
            'link_label' => 'Open dividends',
            'report_id' => $this->reportId,
        ];
    }
}

