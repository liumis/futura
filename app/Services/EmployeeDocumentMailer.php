<?php

namespace App\Services;

use App\Enums\ActivityLogEvent;
use App\Enums\SystemEmailType;
use App\Models\Document;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class EmployeeDocumentMailer
{
    public static function defaultBody(Document $document, ?Employee $employee = null): string
    {
        $name = trim((string) ($employee?->fullName() ?? ''));
        $hello = $name !== '' ? 'Hello '.$name.',' : 'Hello,';
        $title = trim((string) $document->name) ?: 'the document';

        return $hello."\n\nPlease find the attached document: ".$title.".\n";
    }

    public static function send(
        Document $document,
        string $to,
        string $body,
        ?User $actor = null,
        SystemEmailType $type = SystemEmailType::EmployeeDocument,
    ): void {
        $to = trim($to);
        $body = trim($body);
        $subject = trim((string) $document->name) ?: 'Document';
        $actorId = $actor instanceof User ? (int) $actor->getKey() : auth()->id();

        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException($to === '' ? 'Email address is required.' : 'Invalid email address: '.$to);
        }

        if ($body === '') {
            throw new RuntimeException('Email text is empty.');
        }

        if (! DocumentBinaryStore::hasFile($document)) {
            throw new RuntimeException('Document file is missing.');
        }

        $from = SystemMail::resolveFrom();
        $fromAddress = $from['address'];
        $fromName = $from['name'];
        $fromLabel = sprintf('%s <%s>', $fromName, $fromAddress);

        if (! SystemMail::canSend($type)) {
            $blocked = EmailTestMode::isEnabled()
                ? EmailTestMode::blockedMessage()
                : SystemMail::disabledMessage($type);

            self::record($document, $to, $subject, $body, $fromLabel, $actorId, 'blocked', $blocked);

            throw new RuntimeException($blocked);
        }

        try {
            $attachments = DocumentBinaryStore::emailAttachments($document);
            $fileNames = array_map(
                static fn (array $attachment): string => $attachment['name'],
                $attachments,
            );

            Mail::raw($body, function ($message) use ($to, $subject, $fromAddress, $fromName, $attachments): void {
                $message->getHeaders()->addTextHeader('X-Futura-Email-Log', 'handled');
                $message->from($fromAddress, $fromName);
                $message->to($to)->subject($subject);

                foreach ($attachments as $attachment) {
                    $message->attachData($attachment['binary'], $attachment['name'], ['mime' => $attachment['mime']]);
                }
            });
        } catch (Throwable $exception) {
            self::record($document, $to, $subject, $body, $fromLabel, $actorId, 'failed', $exception->getMessage());

            throw new RuntimeException('Document email failed: '.$exception->getMessage(), previous: $exception);
        }

        self::record(
            $document,
            $to,
            $subject,
            $body,
            $fromLabel,
            $actorId,
            'sent',
            'Attachment: '.implode(', ', $fileNames),
        );
    }

    private static function record(
        Document $document,
        string $to,
        string $subject,
        string $body,
        string $fromLabel,
        ?int $actorId,
        string $status,
        string $note,
    ): void {
        EmailLogWriter::logManual(
            to: $to,
            subject: $subject,
            body: $body,
            from: $fromLabel,
            userId: $actorId,
            bodyAppendix: $note,
        );

        $sent = $status === 'sent';
        ActivityLogger::log(
            ActivityLogEvent::DocumentEmailed,
            $sent
                ? 'Document emailed to '.$to.': '.$subject
                : 'Document email was not sent to '.$to.': '.$note,
            $document,
            [
                'to' => $to,
                'subject' => $subject,
                'status' => $status,
            ],
            userId: $actorId,
        );
    }
}
