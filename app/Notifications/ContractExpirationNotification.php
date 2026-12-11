<?php

namespace App\Notifications;

use App\Enums\NotificationType;
use App\Notifications\Concerns\GatesByNotificationType;
use Illuminate\Notifications\Notification;

class ContractExpirationNotification extends Notification
{
    use GatesByNotificationType;

    /**
     * @param  'one_month'  $stage
     * @param  'employee'|'responsible'  $audience
     */
    public function __construct(
        public int $contractId,
        public string $employeeName,
        public string $url,
        public string $validToDateLabel,
        public string $stage,
        public string $audience,
    ) {}

    protected function notificationType(): NotificationType
    {
        return $this->audience === 'employee'
            ? NotificationType::Personal
            : NotificationType::ContractExpiration;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $isEmployee = $this->audience === 'employee';

        return [
            'type' => $this->notificationType()->value,
            'title' => $isEmployee
                ? 'Your fixed-term contract ends in 1 month'
                : 'Fixed-term contract ending in 1 month',
            'body' => $isEmployee
                ? 'Your employment contract is valid to '.$this->validToDateLabel.'.'
                : $this->employeeName.' — contract valid to '.$this->validToDateLabel.'.',
            'icon' => 'heroicon-o-calendar-days',
            'color' => 'warning',
            'url' => $this->url,
            'link_label' => 'Open contract',
            'employee_contract_id' => $this->contractId,
            'stage' => $this->stage,
            'audience' => $this->audience,
        ];
    }
}
