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

    /** @var list<string> */
    public const LANGS = [EmployeePayslipPdfGenerator::LANG_LT, EmployeePayslipPdfGenerator::LANG_EN];

    public static function ensureDocumentTypeExists(): DocumentType
    {
        return DocumentType::query()->firstOrCreate(
            ['name' => self::DOCUMENT_TYPE_NAME],
            ['group_by_year' => true],
        );
    }

    /**
     * Generate LT and EN payslip PDFs, store them in SharePoint/Documents, link them on the payment
     * and optionally email the employee's personal address.
     *
     * @return array{document: Document, document_en: Document, emailed: bool, email_message: string|null}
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
        $created = false;

        $documents = [];
        $generated = false;
        foreach (self::LANGS as $lang) {
            $existing = self::documentFor($payment, $lang);
            if ($existing instanceof Document && ! $forceRegenerate) {
                $documents[$lang] = $existing;

                continue;
            }

            $documents[$lang] = self::storeLanguage($payment, $employee, $lang, $existing, $actor, $allowLocalStorage);
            $created = $created || $existing === null;
            $generated = true;
        }

        $attributes = [
            'payslip_document_id' => $documents[EmployeePayslipPdfGenerator::LANG_LT]->getKey(),
            'payslip_en_document_id' => $documents[EmployeePayslipPdfGenerator::LANG_EN]->getKey(),
        ];
        if ($generated || blank($payment->payslip_generated_at)) {
            $stamp = $documents[EmployeePayslipPdfGenerator::LANG_LT]->updated_at
                ?? $documents[EmployeePayslipPdfGenerator::LANG_LT]->created_at;
            $attributes['payslip_generated_at'] = $generated || $stamp === null ? now() : $stamp;
        }

        $payment->forceFill($attributes)->saveQuietly();
        $payment->setRelation('payslipDocument', $documents[EmployeePayslipPdfGenerator::LANG_LT]);
        $payment->setRelation('payslipEnDocument', $documents[EmployeePayslipPdfGenerator::LANG_EN]);

        $result = [
            'document' => $documents[EmployeePayslipPdfGenerator::LANG_LT],
            'document_en' => $documents[EmployeePayslipPdfGenerator::LANG_EN],
            'emailed' => false,
            'email_message' => null,
        ];

        if (! $email) {
            return $result;
        }

        if (! $created) {
            $result['email_message'] = $forceRegenerate
                ? 'Payslip regenerated (email not re-sent).'
                : 'Payslip already exists.';

            return $result;
        }

        $send = self::send($payment, null, self::LANGS, $actor);
        $result['emailed'] = $send['sent'];
        $result['email_message'] = $send['message'];

        return $result;
    }

    /**
     * Email the payslip PDFs. Defaults to the employee's personal email; the outcome is stored on the
     * payment (sent at / to / status) and in the activity log.
     *
     * @param  list<string>  $langs
     * @return array{sent: bool, status: string, message: string|null}
     */
    public static function send(
        EmployeeMonthlyPayment $payment,
        ?string $to = null,
        array $langs = self::LANGS,
        ?User $actor = null,
    ): array {
        $payment->loadMissing('employee');
        $employee = $payment->employee;
        if (! $employee instanceof Employee) {
            throw new RuntimeException('Payment has no employee.');
        }

        $actor ??= auth()->user();
        $langs = array_values(array_intersect(self::LANGS, $langs));
        if ($langs === []) {
            $langs = self::LANGS;
        }

        $to = trim((string) ($to ?? self::defaultRecipient($employee) ?? ''));
        if ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return self::recordSend($payment, $to, $langs, self::STATUS_FAILED, $to === '' ? 'Employee has no email address.' : 'Invalid email address: '.$to, $actor);
        }

        $documents = self::createForPayment($payment, $actor, email: false);
        $attachments = [];
        foreach ($langs as $lang) {
            $attachments[] = [
                'binary' => EmployeePayslipPdfGenerator::generate($payment, $lang),
                'file_name' => self::fileName($payment, $employee, $lang),
                'document_id' => (int) $documents[$lang === EmployeePayslipPdfGenerator::LANG_EN ? 'document_en' : 'document']->getKey(),
            ];
        }

        $employeeName = $employee->fullName() ?: 'employee';
        $period = self::period($payment);
        $subject = $langs === [EmployeePayslipPdfGenerator::LANG_EN]
            ? trim('Payslip'.($period !== '' ? ' '.$period : '').' — '.$employeeName)
            : trim('Atsiskaitymo lapelis'.($period !== '' ? ' '.$period : '').' — '.$employeeName);
        $body = self::emailBody($employeeName, $period, $langs);
        $documentRef = 'Payslip document #'.implode(', #', array_column($attachments, 'document_id'));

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

            return self::recordSend($payment, $to, $langs, self::STATUS_BLOCKED, $blocked, $actor);
        }

        try {
            $sentMessage = Mail::raw($body, function ($message) use ($to, $subject, $fromAddress, $fromName, $attachments): void {
                $message->getHeaders()->addTextHeader('X-Futura-Email-Log', 'handled');
                $message->to($to)->subject($subject);
                $message->from($fromAddress, $fromName);
                foreach ($attachments as $attachment) {
                    $message->attachData($attachment['binary'], $attachment['file_name'], ['mime' => 'application/pdf']);
                }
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

            return self::recordSend($payment, $to, $langs, self::STATUS_FAILED, 'Payslip email failed: '.$e->getMessage(), $actor);
        }

        return self::recordSend($payment, $to, $langs, self::STATUS_SENT, null, $actor);
    }

    public static function documentFor(EmployeeMonthlyPayment $payment, string $lang): ?Document
    {
        $payment->loadMissing(['payslipDocument', 'payslipEnDocument']);

        return $lang === EmployeePayslipPdfGenerator::LANG_EN
            ? $payment->payslipEnDocument
            : $payment->payslipDocument;
    }

    private static function storeLanguage(
        EmployeeMonthlyPayment $payment,
        Employee $employee,
        string $lang,
        ?Document $existing,
        mixed $actor,
        bool $allowLocalStorage,
    ): Document {
        $binary = EmployeePayslipPdfGenerator::generate($payment, $lang);
        $type = self::ensureDocumentTypeExists();
        $employeeName = $employee->fullName() ?: ('#'.$employee->getKey());
        $period = self::period($payment) ?: now()->format('Y-m');
        $documentName = $lang === EmployeePayslipPdfGenerator::LANG_EN
            ? sprintf('Payslip — %s — %s (EN)', $employeeName, $period)
            : sprintf('Atsiskaitymo lapelis — %s — %s (LT)', $employeeName, $period);
        $fileName = self::fileName($payment, $employee, $lang);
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

        ActivityLogger::logReportGenerated('Employee payslip PDF ('.strtoupper($lang).')', 'pdf', $payment, [
            'document_id' => $document->getKey(),
            'employee_id' => $employee->getKey(),
            'lang' => $lang,
            'mode' => $existing instanceof Document ? 'regenerated' : 'created',
        ]);

        return $document->fresh(['documentType']) ?? $document;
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

    private static function fileName(EmployeeMonthlyPayment $payment, Employee $employee, string $lang): string
    {
        return sprintf(
            'payslip-%s-%s-%s.pdf',
            Str::slug($employee->fullName() ?: '', '-') ?: 'employee',
            $payment->getKey(),
            $lang,
        );
    }

    /**
     * @param  list<string>  $langs
     */
    private static function emailBody(string $employeeName, string $period, array $langs): string
    {
        $companyName = trim((string) (CompanySetting::instance()->company_name ?? '')) ?: 'Futura';
        $name = $employeeName !== 'employee' ? ', '.$employeeName : '';

        $lt = [
            'Sveiki'.$name.',',
            '',
            'Siunčiame Jūsų atsiskaitymo lapelį'.($period !== '' ? ' už laikotarpį '.$period : '').'.',
            '',
            'Pagarbiai,',
            $companyName,
        ];
        $en = [
            'Hello'.$name.',',
            '',
            'Please find attached your payslip'.($period !== '' ? ' for '.$period : '').'.',
            '',
            'Kind regards,',
            $companyName,
        ];

        if ($langs === [EmployeePayslipPdfGenerator::LANG_EN]) {
            return implode("\n", $en);
        }
        if ($langs === [EmployeePayslipPdfGenerator::LANG_LT]) {
            return implode("\n", $lt);
        }

        return implode("\n", [...$lt, '', '---', '', ...$en]);
    }

    /**
     * @param  list<string>  $langs
     * @return array{sent: bool, status: string, message: string|null}
     */
    private static function recordSend(
        EmployeeMonthlyPayment $payment,
        string $to,
        array $langs,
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
                'Payslip %s %s %s (%s)',
                self::period($payment),
                $sent ? 'sent to' : 'not sent to',
                $to !== '' ? $to : '—',
                strtoupper(implode('+', $langs)),
            ),
            $payment,
            [
                'employee_id' => $payment->employee_id,
                'to' => $to,
                'langs' => $langs,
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
