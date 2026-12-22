<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class LeavePaymentCalculationDocumentGenerator
{
    public const DOCUMENT_TYPE_NAME = 'VDU skaičiavimas / Leave pay calculation';

    /**
     * @param  array<string, mixed>  $calculation
     */
    public static function syncFor(LeaveRequest $leave, array $calculation, ?User $creator = null): Document
    {
        $leave->loadMissing(['employee', 'leaveRequestType', 'paymentCalculationDocument']);

        if (filled($leave->payment_calculation_document_id) && $leave->paymentCalculationDocument !== null) {
            return self::regenerateFor($leave, $calculation);
        }

        return self::createFor($leave, $calculation, $creator);
    }

    /**
     * @param  array<string, mixed>  $calculation
     */
    public static function createFor(LeaveRequest $leave, array $calculation, ?User $creator = null): Document
    {
        [$type, $documentName, $binary, $fileName] = self::buildPayload($leave, $calculation);

        $document = Document::query()->create([
            'document_date' => now(),
            'name' => $documentName,
            'document_type_id' => $type->getKey(),
            'file_path' => null,
            // Owner = employee the leave belongs to (not the accountant who generated it).
            'user_uploaded_id' => self::ownerUserId($leave, $creator),
            'flag_approved' => true,
            'content_hash' => hash('sha256', $binary),
            'pdf_hash' => hash('sha256', $binary),
        ]);

        self::upload($leave, $document, $binary, $fileName);

        $leave->forceFill([
            'payment_calculation_document_id' => $document->getKey(),
        ])->saveQuietly();

        ActivityLogger::logReportGenerated('Leave pay VDU calculation PDF', 'pdf', $leave, [
            'document_id' => $document->getKey(),
            'mode' => 'created',
        ]);

        return $document->fresh(['documentType']);
    }

    /**
     * @param  array<string, mixed>  $calculation
     */
    public static function regenerateFor(LeaveRequest $leave, array $calculation): Document
    {
        $document = $leave->paymentCalculationDocument;
        if ($document === null) {
            return self::createFor($leave, $calculation, auth()->user());
        }

        [$type, $documentName, $binary, $fileName] = self::buildPayload($leave, $calculation);

        $document->forceFill([
            'document_date' => now(),
            'name' => $documentName,
            'document_type_id' => $type->getKey(),
            'user_uploaded_id' => self::ownerUserId($leave, auth()->user()),
            'content_hash' => hash('sha256', $binary),
            'pdf_hash' => hash('sha256', $binary),
        ])->save();

        self::upload($leave, $document->fresh(['documentType']), $binary, $fileName);

        ActivityLogger::logReportGenerated('Leave pay VDU calculation PDF', 'pdf', $leave, [
            'document_id' => $document->getKey(),
            'mode' => 'regenerated',
        ]);

        return $document->fresh(['documentType']);
    }

    /**
     * Document Owner = leave subject (employee user), not who generated the PDF.
     */
    protected static function ownerUserId(LeaveRequest $leave, ?User $creator = null): ?int
    {
        $leave->loadMissing('employee');
        $employee = $leave->employee;
        $subjectUserId = $employee !== null ? (int) ($employee->user_id ?? 0) : 0;

        if ($subjectUserId > 0) {
            return $subjectUserId;
        }

        return $creator?->getKey() ?? auth()->id();
    }

    /**
     * @param  array<string, mixed>  $calculation
     * @return array{0: DocumentType, 1: string, 2: string, 3: string}
     */
    protected static function buildPayload(LeaveRequest $leave, array $calculation): array
    {
        $type = DocumentType::query()->firstOrCreate(
            ['name' => self::DOCUMENT_TYPE_NAME],
            ['group_by_year' => true],
        );

        $employee = $leave->employee instanceof Employee ? $leave->employee : null;
        $employeeName = $employee?->fullName() ?: ('#'.$leave->employee_id);
        $documentName = sprintf('Vidutinio darbo užmokesčio skaičiavimas — %s', $employeeName);
        $binary = LeavePaymentCalculationPdfGenerator::generate($leave, $calculation);
        $fileName = sprintf('vdu-skaiciavimas-%s.pdf', $leave->getKey());

        return [$type, $documentName, $binary, $fileName];
    }

    protected static function upload(LeaveRequest $leave, Document $document, string $binary, string $fileName): void
    {
        try {
            DocumentBinaryStore::storeBinary($document, $binary, $fileName);
        } catch (Throwable $exception) {
            Log::warning('Leave payment calculation document SharePoint upload failed', [
                'leave_request_id' => $leave->getKey(),
                'document_id' => $document->getKey(),
                'message' => $exception->getMessage(),
            ]);

            throw new RuntimeException(
                'VDU calculation PDF storage failed: '.$exception->getMessage(),
                previous: $exception,
            );
        }
    }
}
