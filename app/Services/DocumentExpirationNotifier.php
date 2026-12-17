<?php

namespace App\Services;

use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Models\Document;
use App\Models\DocumentApprover;
use App\Models\User;
use App\Notifications\DocumentExpirationNotification;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class DocumentExpirationNotifier
{
    public const STAGE_ONE_MONTH = 'one_month';

    public const STAGE_TWO_WEEKS = 'two_weeks';

    public const STAGE_EXPIRED = 'expired';

    /**
     * @return list<string>
     */
    public static function stages(): array
    {
        return [
            self::STAGE_ONE_MONTH,
            self::STAGE_TWO_WEEKS,
            self::STAGE_EXPIRED,
        ];
    }

    /**
     * Notify document approvers (+ optional watchers) about upcoming / past expiry.
     *
     * Stages:
     * - one_month: valid_to is 1 month from base date
     * - two_weeks: valid_to is 14 days from base date
     * - expired:   valid_to was yesterday (document has expired)
     *
     * @return int Number of recipient deliveries (in-app + mail counted separately per attempt pair as one user send).
     */
    public static function run(?Carbon $baseDate = null): int
    {
        $base = ($baseDate ?? now())->copy()->startOfDay();

        $sent = 0;
        $sent += self::notifyStage(self::STAGE_ONE_MONTH, $base->copy()->addMonthNoOverflow()->toDateString());
        $sent += self::notifyStage(self::STAGE_TWO_WEEKS, $base->copy()->addDays(14)->toDateString());
        $sent += self::notifyStage(self::STAGE_EXPIRED, $base->copy()->subDay()->toDateString());

        return $sent;
    }

    public static function stageLabel(string $stage): string
    {
        return match ($stage) {
            self::STAGE_ONE_MONTH => 'Expiring in 1 month',
            self::STAGE_TWO_WEEKS => 'Expiring in 2 weeks',
            self::STAGE_EXPIRED => 'Document expired',
            default => 'Document expiration',
        };
    }

    public static function mailSubject(string $stage, string $documentName): string
    {
        return match ($stage) {
            self::STAGE_ONE_MONTH => 'Document expiring in 1 month: '.$documentName,
            self::STAGE_TWO_WEEKS => 'Document expiring in 2 weeks: '.$documentName,
            self::STAGE_EXPIRED => 'Document expired: '.$documentName,
            default => 'Document expiration: '.$documentName,
        };
    }

    /**
     * Approvers who confirmed the document, final approver, and optional watchers.
     *
     * @return Collection<int, User>
     */
    public static function recipients(Document $document): Collection
    {
        $document->loadMissing(['watchers', 'approvers', 'approvedBy']);

        /** @var Collection<int|string, User> $users */
        $users = collect();

        foreach ($document->watchers as $user) {
            if ($user instanceof User) {
                $users->put((int) $user->getKey(), $user);
            }
        }

        foreach ($document->approvers as $user) {
            if (! $user instanceof User) {
                continue;
            }

            $pivot = $user->getRelationValue('pivot');
            if (! $pivot instanceof DocumentApprover || blank($pivot->approved_at)) {
                continue;
            }

            $users->put((int) $user->getKey(), $user);
        }

        if ($document->approvedBy instanceof User) {
            $users->put((int) $document->approvedBy->getKey(), $document->approvedBy);
        }

        return $users
            ->filter(function (User $user): bool {
                if (! (bool) ($user->is_active ?? true)) {
                    return false;
                }

                return ! $user->hasRole(User::ROLE_CUSTOMER);
            })
            ->values();
    }

    protected static function notifyStage(string $stage, string $validToDate): int
    {
        $documents = Document::query()
            ->whereNotNull('valid_to')
            ->whereDate('valid_to', $validToDate)
            ->with(['watchers', 'approvers', 'approvedBy'])
            ->get();

        if ($documents->isEmpty()) {
            return 0;
        }

        $stageLabel = self::stageLabel($stage);
        $sentUsers = 0;

        foreach ($documents as $document) {
            $recipients = self::recipients($document);

            if ($recipients->isEmpty()) {
                continue;
            }

            if (self::alreadyNotified($document, $stage)) {
                continue;
            }

            self::markNotified($document, $stage);

            $url = DocumentResource::getUrl('edit', ['record' => $document]);

            foreach ($recipients as $user) {
                try {
                    $notification = new DocumentExpirationNotification(
                        documentId: (int) $document->getKey(),
                        documentName: (string) $document->name,
                        url: $url,
                        stageLabel: $stageLabel,
                        validToDateLabel: $validToDate,
                        stage: $stage,
                    );

                    $payload = $notification->toArray($user);
                    $metadata = [
                        'document_id' => (int) $document->getKey(),
                        'stage' => $stage,
                        'valid_to' => $validToDate,
                    ];

                    $user->notify($notification);

                    NotificationLogWriter::log(
                        recipient: $user,
                        channel: 'database',
                        notificationType: 'document_expiration',
                        title: (string) ($payload['title'] ?? 'Document expiration reminder'),
                        body: (string) ($payload['body'] ?? ''),
                        url: $url,
                        metadata: $metadata,
                    );

                    DocumentExpirationMailer::send(
                        recipient: $user,
                        document: $document,
                        stage: $stage,
                        validToDateLabel: $validToDate,
                        url: $url,
                    );

                    NotificationLogWriter::log(
                        recipient: $user,
                        channel: 'mail',
                        notificationType: 'document_expiration',
                        title: self::mailSubject($stage, (string) $document->name),
                        body: 'Document: '.$document->name."\nValid to: ".$validToDate,
                        url: $url,
                        metadata: $metadata,
                    );

                    $sentUsers++;
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return $sentUsers;
    }

    protected static function alreadyNotified(Document $document, string $stage): bool
    {
        return DB::table('document_expiration_notices')
            ->where('document_id', $document->getKey())
            ->where('stage', $stage)
            ->exists();
    }

    protected static function markNotified(Document $document, string $stage): void
    {
        DB::table('document_expiration_notices')->insert([
            'document_id' => $document->getKey(),
            'stage' => $stage,
            'notified_at' => now(),
        ]);
    }
}
