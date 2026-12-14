<?php

namespace App\Services;

use App\Enums\ActivityLogEvent;
use App\Enums\SystemEmailType;
use App\Models\CompanySetting;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Employee;
use App\Models\EmployeeMonthlyPayment;
use App\Models\SharepointSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class EmployeePayslipDocumentGenerator
{
    public const DOCUMENT_TYPE_NAME = 'Atsiskaitymo lapelis';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_BLOCKED = 'blocked';

    public static function ensureDocumentTypeExists(): DocumentType
    {
        return DocumentType::query()->firstOrCreate(
            ['name' => self::DOCUMENT_TYPE_NAME],
            ['group_by_year' => true],
        );
    }

    /**
     * Generate one bilingual LT/EN payslip PDF, store it in SharePoint/Documents, link it on the
     * payment and optionally email the employee's personal address.
     *
     * A separate English copy, if one is still linked, is removed.
     *
     * @return array{document: Document, emailed: bool, email_message: string|null}
     */
    public static function createForPayment(
        EmployeeMonthlyPayment $payment,
        ?User $actor = null,
        bool $email = true,
        bool $allowLocalStorage = false,
        bool $forceRegenerate = false,
    ): array {
        $payment->loadMissing(['employee', 'payslipDocument', 'payslipEnDocument']);

        $employee = $payment->employee;
        if (! $employee instanceof Employee) {
            throw new RuntimeException('Payment has no employee.');
        }

        $actor ??= auth()->user();
        $existing = $payment->payslipDocument instanceof Document ? $payment->payslipDocument : null;
        $english = $payment->payslipEnDocument instanceof Document ? $payment->payslipEnDocument : null;
        $created = ! $existing instanceof Document;
        $rebuild = $forceRegenerate || $created || $english instanceof Document;

        if ($rebuild) {
            $previousItemId = $existing instanceof Document ? (string) ($existing->sharepoint_item_id ?? '') : '';
            $document = self::storeBilingual($payment, $employee, $existing, $actor, $allowLocalStorage, $previousItemId);
        } elseif ($existing instanceof Document) {
            $document = $existing;
        } else {
            throw new RuntimeException('Payslip document is missing.');
        }

        $attributes = [
            'payslip_document_id' => $document->getKey(),
            'payslip_en_document_id' => null,
        ];
        if ($rebuild || blank($payment->payslip_generated_at)) {
            $attributes['payslip_generated_at'] = $rebuild ? now() : ($document->updated_at ?? $document->created_at ?? now());
        }

        $payment->forceFill($attributes)->saveQuietly();
        $payment->setRelation('payslipDocument', $document);
        $payment->unsetRelation('payslipEnDocument');

        if ($english instanceof Document && (int) $english->getKey() !== (int) $document->getKey()) {
            self::discardEnglishCopy($english);
        }

        $result = [
            'document' => $document,
            'emailed' => false,
            'email_message' => null,
        ];

        if (! $email) {
            return $result;
        }

        if (! $created) {
            $result['email_message'] = $rebuild
                ? 'Payslip regenerated (email not re-sent).'
                : 'Payslip already exists.';

            return $result;
        }

        $send = self::send($payment, null, $actor);
        $result['emailed'] = $send['sent'];
        $result['email_message'] = $send['message'];

        return $result;
    }

    /**
     * Email the bilingual payslip PDF. Defaults to the employee's personal email; the outcome is stored
     * on the payment (sent at / to / status) and in the activity log.
     *
     * @return array{sent: bool, status: string, message: string|null}
     */
    public static function send(
        EmployeeMonthlyPayment $payment,
        ?string $to = null,
        ?User $actor = null,
    ): array {
        $payment->loadMissing('employee');
        $employee = $payment->employee;
        if (! $employee instanceof Employee) {
            throw new RuntimeException('Payment has no employee.');
        }

        $actor ??= auth()->user();

        $to = trim((string) ($to ?? self::defaultRecipient($employee) ?? ''));
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return self::recordSend($payment, $to, self::STATUS_FAILED, $to === '' ? 'Employee has no email address.' : 'Invalid email address: '.$to, $actor);
        }

        $stored = self::createForPayment($payment, $actor, email: false);
        $attachment = [
            'binary' => EmployeePayslipPdfGenerator::generate($payment),
            'file_name' => self::fileName($payment, $employee),
            'document_id' => (int) $stored['document']->getKey(),
        ];

        $employeeName = $employee->fullName() ?: 'employee';
        $period = self::period($payment);
        $subject = trim('Atsiskaitymo lapelis / Payslip'.($period !== '' ? ' '.$period : '').' — '.$employeeName);
        $body = self::emailBody($employeeName, $period);
        $documentRef = 'Payslip document #'.$attachment['document_id'];

        $from = SystemMail::resolveFrom();
        $fromAddress = $from['address'];
        $fromName = $from['name'];

        if (! SystemMail::canSend(SystemEmailType::Payslip)) {
            $blocked = EmailTestMode::isEnabled()
                ? EmailTestMode::blockedMessage()
                : SystemMail::disabledMessage(SystemEmailType::Payslip);

            EmailLogWriter::logManual(
                to: $to,
                subject: $subject,
                body: $body,
                from: sprintf('%s <%s>', $fromName, $fromAddress),
                bodyAppendix: $blocked.' ('.$documentRef.')',
            );

            return self::recordSend($payment, $to, self::STATUS_BLOCKED, $blocked, $actor);
        }

        try {
            $sentMessage = Mail::raw($body, function ($message) use ($to, $subject, $fromAddress, $fromName, $attachment): void {
                $message->getHeaders()->addTextHeader('X-Futura-Email-Log', 'handled');
                $message->to($to)->subject($subject);
                $message->from($fromAddress, $fromName);
                $message->attachData($attachment['binary'], $attachment['file_name'], ['mime' => 'application/pdf']);
            });

            if ($sentMessage !== null) {
                EmailLogWriter::logFromSentMessage(
                    $sentMessage,
                    $actor instanceof User ? (int) $actor->getKey() : auth()->id(),
                    config('mail.default'),
                    $documentRef,
                );
            }
        } catch (Throwable $e) {
            report($e);

            return self::recordSend($payment, $to, self::STATUS_FAILED, 'Payslip email failed: '.$e->getMessage(), $actor);
        }

        return self::recordSend($payment, $to, self::STATUS_SENT, null, $actor);
    }

    private static function storeBilingual(
        EmployeeMonthlyPayment $payment,
        Employee $employee,
        ?Document $existing,
        mixed $actor,
        bool $allowLocalStorage,
        string $previousItemId,
    ): Document {
        $binary = EmployeePayslipPdfGenerator::generate($payment);
        $type = self::ensureDocumentTypeExists();
        $employeeName = $employee->fullName() ?: ('#'.$employee->getKey());
        $period = self::period($payment) ?: now()->format('Y-m');
        $documentName = sprintf('Atsiskaitymo lapelis / Payslip — %s — %s', $employeeName, $period);
        $fileName = self::fileName($payment, $employee);
        $hash = hash('sha256', $binary);

        if ($existing instanceof Document) {
            $existing->forceFill([
                'document_date' => $payment->payment_date ?? $existing->document_date ?? now(),
                'name' => $documentName,
                'document_type_id' => $type->getKey(),
                'content_hash' => $hash,
                'pdf_hash' => $hash,
            ])->save();
            $document = $existing;
        } else {
            $document = Document::query()->create([
                'document_date' => $payment->payment_date ?? now(),
                'name' => $documentName,
                'document_type_id' => $type->getKey(),
                'file_path' => null,
                'user_uploaded_id' => $actor instanceof User ? $actor->getKey() : null,
                'flag_approved' => true,
                'user_approved_id' => $actor instanceof User ? $actor->getKey() : null,
                'approval_date' => now(),
                'content_hash' => $hash,
                'pdf_hash' => $hash,
            ]);
        }

        self::persistPdf($document, $binary, $fileName, $allowLocalStorage);
        self::deleteReplacedSharepointItem($document, $previousItemId);

        ActivityLogger::logReportGenerated('Employee payslip PDF (LT/EN)', 'pdf', $payment, [
            'document_id' => $document->getKey(),
            'employee_id' => $employee->getKey(),
            'lang' => EmployeePayslipPdfGenerator::LANG_BILINGUAL,
            'mode' => $existing instanceof Document ? 'regenerated' : 'created',
        ]);

        return $document->fresh(['documentType']) ?? $document;
    }

    private static function discardEnglishCopy(Document $english): void
    {
        try {
            $english->forceDelete();
        } catch (Throwable $exception) {
            report($exception);
            Log::warning('Separate English payslip could not be deleted', [
                'document_id' => $english->getKey(),
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private static function deleteReplacedSharepointItem(Document $document, string $previousItemId): void
    {
        $previousItemId = trim($previousItemId);
        if ($previousItemId === '') {
            return;
        }

        $document->refresh();
        $current = trim((string) ($document->sharepoint_item_id ?? ''));
        if ($current === $previousItemId) {
            return;
        }

        $settings = SharepointSetting::instance();
        if (! $settings->isReady()) {
            return;
        }

        try {
            SharepointGraphClient::make($settings)->deleteItem($previousItemId);
        } catch (Throwable $exception) {
            Log::warning('Previous payslip SharePoint file was not deleted', [
                'document_id' => $document->getKey(),
                'item_id' => $previousItemId,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    public static function defaultRecipient(Employee $employee): ?string
    {
        foreach ([$employee->email, $employee->company_email] as $email) {
            if (filled($email)) {
                return trim((string) $email);
            }
        }

        return null;
    }

    public static function period(EmployeeMonthlyPayment $payment): string
    {
        return filled($payment->payment_date)
            ? Carbon::parse((string) $payment->payment_date)->format('Y-m')
            : '';
    }

    private static function fileName(EmployeeMonthlyPayment $payment, Employee $employee): string
    {
        return sprintf(
            'payslip-%s-%s.pdf',
            Str::slug($employee->fullName() ?: '', '-') ?: 'employee',
            $payment->getKey(),
        );
    }

    private static function emailBody(string $employeeName, string $period): string
    {
        $companyName = trim((string) (CompanySetting::instance()->company_name ?? '')) ?: 'Futura';
        $name = $employeeName !== 'employee' ? ', '.$employeeName : '';
        $ltPeriod = $period !== '' ? ' už laikotarpį '.$period : '';
        $enPeriod = $period !== '' ? ' for '.$period : '';

        return implode("\n", [
            'Sveiki'.$name.',',
            '',
            'Siunčiame Jūsų atsiskaitymo lapelį'.$ltPeriod.' (LT / EN).',
            '',
            'Pagarbiai,',
            $companyName,
            '',
            '---',
            '',
            'Hello'.$name.',',
            '',
            'Please find attached your payslip'.$enPeriod.' (LT / EN).',
            '',
            'Kind regards,',
            $companyName,
        ]);
    }

    /**
     * @return array{sent: bool, status: string, message: string|null}
     */
    private static function recordSend(
        EmployeeMonthlyPayment $payment,
        string $to,
        string $status,
        ?string $error,
        mixed $actor,
    ): array {
        $sent = $status === self::STATUS_SENT;
        $actorId = $actor instanceof User ? (int) $actor->getKey() : null;

        $payment->forceFill([
            'payslip_sent_at' => now(),
            'payslip_sent_to' => $to !== '' ? $to : null,
            'payslip_send_status' => $status,
            'payslip_send_error' => $error,
            'payslip_sent_by' => $actorId,
        ])->saveQuietly();

        ActivityLogger::log(
            $sent ? ActivityLogEvent::PayslipSent : ActivityLogEvent::PayslipSendFailed,
            sprintf(
                'Payslip %s %s %s',
                self::period($payment),
                $sent ? 'sent to' : 'not sent to',
                $to !== '' ? $to : '—',
            ),
            $payment,
            [
                'employee_id' => $payment->employee_id,
                'to' => $to,
                'lang' => EmployeePayslipPdfGenerator::LANG_BILINGUAL,
                'status' => $status,
                'error' => $error,
                'payslip_document_id' => $payment->payslip_document_id,
                'payslip_en_document_id' => $payment->payslip_en_document_id,
            ],
            userId: $actorId,
            allowWithoutUser: true,
        );

        return ['sent' => $sent, 'status' => $status, 'message' => $error];
    }

    private static function persistPdf(
        Document $document,
        string $binary,
        string $fileName,
        bool $allowLocalStorage,
    ): void {
        if (SharepointSetting::instance()->isReady()) {
            try {
                DocumentBinaryStore::storeBinary(
                    $document->fresh(['documentType']),
                    $binary,
                    $fileName,
                );

                return;
            } catch (Throwable $exception) {
                Log::warning('Payslip SharePoint upload failed', [
                    'document_id' => $document->getKey(),
                    'message' => $exception->getMessage(),
                ]);

                if (! $allowLocalStorage) {
                    throw new RuntimeException(
                        'Payslip PDF storage failed: '.$exception->getMessage(),
                        previous: $exception,
                    );
                }
            }
        } elseif (! $allowLocalStorage) {
            throw new RuntimeException('SharePoint must be enabled and configured. Documents are stored only on SharePoint.');
        }

        $path = 'employee-payslips/'.$fileName;
        Storage::disk('public')->put($path, $binary);
        $document->forceFill([
            'file_path' => $path,
        ])->save();
    }
}
