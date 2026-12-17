<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Notifications\Concerns\GatesByNotificationType;
use App\Services\DocumentExpirationNotifier;
use Illuminate\Notifications\Notification;

class DocumentExpirationNotification extends Notification
{
    use GatesByNotificationType;

    /**
     * @param  'one_month'|'two_weeks'|'expired'|string  $stage
     */
    public function __construct(
        public int $documentId,
        public string $documentName,
        public string $url,
        public string $stageLabel,
        public string $validToDateLabel,
        public string $stage,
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
        $color = match ($this->stage) {
            DocumentExpirationNotifier::STAGE_EXPIRED => 'danger',
            DocumentExpirationNotifier::STAGE_TWO_WEEKS => 'warning',
            default => 'gray',
        };

        return [
            'type' => NotificationType::Personal->value,
            'title' => 'Document expiration reminder',
            'body' => $this->stageLabel.' — '.$this->documentName.' (valid to '.$this->validToDateLabel.')',
            'icon' => 'heroicon-o-clock',
            'color' => $color,
            'url' => $this->url,
            'link_label' => 'Open document',
            'document_id' => $this->documentId,
            'stage' => $this->stage,
        ];
    }
}
