<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Models\User;
use App\Notifications\DirectMessageNotification;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class StaffDirectMessageSender
{
    /**
     * @param  list<int|string>  $recipientIds
     * @return int Number of users notified (after preference gating via notification channel).
     */
    public static function send(User $sender, array $recipientIds, string $body): int
    {
        if (! self::canSend($sender)) {
            throw ValidationException::withMessages([
                'recipient_ids' => 'Only staff can send direct messages.',
            ]);
        }

        $body = trim($body);
        if ($body === '') {
            throw ValidationException::withMessages([
                'body' => 'Message is required.',
            ]);
        }

        $ids = collect($recipientIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0 && $id !== (int) $sender->getKey())
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            throw ValidationException::withMessages([
                'recipient_ids' => 'Select at least one recipient.',
            ]);
        }

        $recipients = self::staffRecipientsQuery()
            ->whereIn('id', $ids->all())
            ->get();

        if ($recipients->count() !== $ids->count()) {
            throw ValidationException::withMessages([
                'recipient_ids' => 'One or more recipients are invalid.',
            ]);
        }

        $title = 'Message from '.$sender->displayName();
        $notification = new DirectMessageNotification(
            title: $title,
            body: $body,
            senderId: (int) $sender->getKey(),
        );

        $sent = 0;
        foreach ($recipients as $recipient) {
            if (! $recipient->wantsNotification(NotificationType::Direct)) {
                continue;
            }

            $recipient->notify($notification);
            $sent++;
        }

        return $sent;
    }

    public static function canSend(User $user): bool
    {
        if (! $user->isActive()) {
            return false;
        }

        return $user->getRoleNames()
            ->intersect(InAppNotificationPreferences::configurableRoleNames())
            ->isNotEmpty();
    }

    /**
     * @return Collection<int, User>
     */
    public static function selectableRecipients(?User $except = null): Collection
    {
        return self::staffRecipientsQuery()
            ->when(
                $except !== null,
                fn ($query) => $query->whereKeyNot($except->getKey()),
            )
            ->orderBy('name')
            ->orderBy('surname')
            ->get();
    }

    /**
     * @return array<int, string>
     */
    public static function recipientOptions(?User $except = null): array
    {
        return self::selectableRecipients($except)
            ->mapWithKeys(fn (User $user): array => [
                $user->getKey() => $user->displayName(),
            ])
            ->all();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<User>
     */
    private static function staffRecipientsQuery()
    {
        return User::query()
            ->where('is_active', true)
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', User::ROLE_CUSTOMER))
            ->whereHas(
                'roles',
                fn ($query) => $query->whereIn('name', InAppNotificationPreferences::configurableRoleNames()),
            );
    }
}
