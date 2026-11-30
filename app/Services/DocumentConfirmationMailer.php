<?php

namespace App\Services;

use App\Enums\SystemEmailType;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

class DocumentConfirmationMailer
{
    public static function send(
        User $recipient,
        Document $document,
        string $dueAtLabel,
        string $url,
    ): void {
        $email = trim((string) ($recipient->email ?? ''));

        if ($email === '') {
            return;
        }

        $subject = 'Please confirm you have read: '.$document->name;

        $body = implode("\n", array_filter([
            'Document: '.$document->name,
            'Due: '.$dueAtLabel,
            '',
            'Please open the link below, view the document, and confirm that you have read it.',
            '',
            'Open: '.$url,
        ], static fn (string $line): bool => trim($line) !== ''));

        $from = SystemMail::resolveFrom();
        $fromFormatted = sprintf('%s <%s>', $from['name'], $from['address']);

        if (! SystemMail::canSend(SystemEmailType::DocumentConfirmation)) {
            EmailLogWriter::logManual(
                to: $email,
                subject: $subject,
                body: $body,
                from: $fromFormatted,
                bodyAppendix: EmailTestMode::isEnabled()
                    ? EmailTestMode::blockedMessage()
                    : SystemMail::disabledMessage(SystemEmailType::DocumentConfirmation),
            );

            return;
        }

        Mail::raw($body, function ($message) use ($email, $subject, $from): void {
            $message->to($email)->subject($subject);
            $message->from($from['address'], $from['name']);
        });
    }
}
