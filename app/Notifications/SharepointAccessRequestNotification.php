<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class SharepointAccessRequestNotification extends Notification
{
    public function __construct(
        public string $customerLabel,
        public string $url,
        public int $customerId,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'SharePoint access requested',
            'body' => $this->customerLabel.' asked for an invitation to the product documents.',
            'icon' => 'heroicon-o-envelope',
            'color' => 'warning',
            'url' => $this->url,
            'link_label' => 'Open customer',
            'customer' => $this->customerLabel,
            'customer_id' => $this->customerId,
        ];
    }
}
