<?php

namespace App\Services;

use App\Enums\DocumentSignatureMark;
use App\Enums\DocumentStatus;
use App\Enums\DocumentTypeWorkflowMode;
use App\Models\Document;
use App\Models\DocumentType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class DocumentNoApprovalNeeded
{
    public static function assignIfNeeded(Document $document): void
    {
        if (! self::schemaReady()) {
            return;
        }

        $type = self::typeFor($document);
        if (! $type instanceof DocumentType || $type->workflowMode() !== DocumentTypeWorkflowMode::None) {
            return;
        }

        if (! self::shouldMark($document)) {
            return;
        }

        $document->status = DocumentStatus::NotNeeded->value;
        $document->status_changed_at = now();

        if ((bool) $document->flag_approved) {
            $document->flag_approved = false;
            $document->user_approved_id = null;
            $document->approval_date = null;
        }
    }

    public static function syncType(DocumentType $type, bool $reopenWhenWorkflowRequired = false): void
    {
        if (! self::schemaReady() || ! $type->exists) {
            return;
        }

        if ($type->workflowMode() === DocumentTypeWorkflowMode::None) {
            $payload = [
                'status' => DocumentStatus::NotNeeded->value,
                'status_changed_at' => now(),
                'updated_at' => now(),
            ];

            if (Schema::hasColumn('documents', 'flag_approved')) {
                $payload['flag_approved'] = false;
            }

            if (Schema::hasColumn('documents', 'user_approved_id')) {
                $payload['user_approved_id'] = null;
            }

            if (Schema::hasColumn('documents', 'approval_date')) {
                $payload['approval_date'] = null;
            }

            self::markableDocuments($type)->update($payload);

            return;
        }

        if (! $reopenWhenWorkflowRequired) {
            return;
        }

        self::documentsOfType($type)
            ->where('status', DocumentStatus::NotNeeded->value)
            ->update([
                'status' => DocumentStatus::New->value,
                'status_changed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public static function syncAllOpenDocuments(): void
    {
        if (! self::schemaReady()) {
            return;
        }

        DocumentType::query()
            ->where('signature_required', false)
            ->where('approval_required', false)
            ->orderBy('id')
            ->each(function (DocumentType $type): void {
                self::syncType($type);
            });
    }

    private static function schemaReady(): bool
    {
        return Schema::hasTable('documents')
            && Schema::hasTable('document_types')
            && Schema::hasColumn('documents', 'status')
            && Schema::hasColumn('document_types', 'signature_required')
            && Schema::hasColumn('document_types', 'approval_required');
    }

    private static function typeFor(Document $document): ?DocumentType
    {
        $typeId = (int) ($document->document_type_id ?? 0);
        if ($typeId <= 0) {
            return null;
        }

        if (
            $document->relationLoaded('documentType')
            && $document->documentType instanceof DocumentType
            && (int) $document->documentType->getKey() === $typeId
        ) {
            return $document->documentType;
        }

        return DocumentType::query()->find($typeId);
    }

    private static function shouldMark(Document $document): bool
    {
        if (self::hasRecordedSignature($document) || self::hasRealApproval($document)) {
            return false;
        }

        $status = $document->status;
        $statusValue = $status instanceof DocumentStatus
            ? $status->value
            : trim((string) ($status ?? ''));

        return ! in_array($statusValue, [
            DocumentStatus::Cancelled->value,
            DocumentStatus::Signed->value,
            DocumentStatus::PaperSigned->value,
            DocumentStatus::ApprovedOutside->value,
        ], true);
    }

    private static function hasRecordedSignature(Document $document): bool
    {
        $mark = $document->signature_mark;
        $value = $mark instanceof DocumentSignatureMark
            ? $mark->value
            : trim((string) ($mark ?? ''));

        return in_array($value, [
            DocumentSignatureMark::Physical->value,
            DocumentSignatureMark::Electronic->value,
        ], true);
    }

    private static function hasRealApproval(Document $document): bool
    {
        if (! Schema::hasColumn('documents', 'confirmed_ip')) {
            return false;
        }

        return filled($document->confirmed_ip);
    }

    /**
     * @return \Illuminate\Database\Query\Builder
     */
    private static function markableDocuments(DocumentType $type)
    {
        $query = self::documentsOfType($type)
            ->where(function ($query): void {
                $query->whereNull('signature_mark')
                    ->orWhereNotIn('signature_mark', [
                        DocumentSignatureMark::Physical->value,
                        DocumentSignatureMark::Electronic->value,
                    ]);
            })
            ->where(function ($query): void {
                $query->whereNull('status')
                    ->orWhereNotIn('status', [
                        DocumentStatus::Cancelled->value,
                        DocumentStatus::Signed->value,
                        DocumentStatus::PaperSigned->value,
                        DocumentStatus::ApprovedOutside->value,
                    ]);
            });

        if (Schema::hasColumn('documents', 'confirmed_ip')) {
            $query->where(function ($query): void {
                $query->whereNull('confirmed_ip')
                    ->orWhere('confirmed_ip', '');
            });
        }

        return $query;
    }

    /**
     * @return \Illuminate\Database\Query\Builder
     */
    private static function documentsOfType(DocumentType $type)
    {
        $query = DB::table('documents')
            ->where('document_type_id', $type->getKey());

        if (Schema::hasColumn('documents', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query;
    }
}
