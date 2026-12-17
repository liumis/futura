<?php

namespace App\Services;

use App\Enums\SystemEmailType;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

class DocumentExpirationMailer
{
    /**
     * @param  'one_month'|'two_weeks'|'expired'|string  $stage
     */
    public static function send(
        User $recipient,
        Document $document,
        string $stage,
        string $validToDateLabel,
        string $url,
    ): void {
        $email = trim((string) ($recipient->email ?? ''));

        if ($email === '') {
            return;
        }

        $stageLabel = match ($stage) {
            DocumentExpirationNotifier::STAGE_ONE_MONTH => 'In 1 month',
            DocumentExpirationNotifier::STAGE_TWO_WEEKS => 'In 2 weeks',
            DocumentExpirationNotifier::STAGE_EXPIRED => 'Expired',
            default => 'Reminder',
        };

        $subject = DocumentExpirationNotifier::mailSubject($stage, (string) $document->name);

        $body = implode("\n", array_filter([
            'Document: '.$document->name,
            'Valid to: '.$validToDateLabel,
            $stageLabel.' reminder',
            '',
            'Open in admin: '.$url,
        ], static fn (string $line): bool => trim($line) !== ''));

        $from = SystemMail::resolveFrom();
        $fromFormatted = sprintf('%s <%s>', $from['name'], $from['address']);

        if (! SystemMail::canSend(SystemEmailType::DocumentExpiration)) {
            EmailLogWriter::logManual(
                to: $email,
                subject: $subject,
                body: $body,
                from: $fromFormatted,
                bodyAppendix: EmailTestMode::isEnabled()
                    ? EmailTestMode::blockedMessage()
                    : SystemMail::disabledMessage(SystemEmailType::DocumentExpiration),
            );

            return;
        }

        Mail::raw($body, function ($message) use ($email, $subject, $from): void {
            $message->to($email)->subject($subject);
            $message->from($from['address'], $from['name']);
        });
    }
}
