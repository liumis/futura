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

        if ((bool) $document->flag_approved) {
            return;
        }

        $status = $document->status;
        $statusValue = $status instanceof DocumentStatus
            ? $status->value
            : trim((string) ($status ?? ''));

        if ($statusValue !== '' && $statusValue !== DocumentStatus::New->value) {
            return;
        }

        if (self::hasRecordedSignature($document)) {
            return;
        }

        $document->status = DocumentStatus::NotNeeded->value;
        $document->status_changed_at = now();
    }

    public static function syncType(DocumentType $type, bool $reopenWhenWorkflowRequired = false): void
    {
        if (! self::schemaReady() || ! $type->exists) {
            return;
        }

        if ($type->workflowMode() === DocumentTypeWorkflowMode::None) {
            self::openDocuments($type)
                ->where(function ($query): void {
                    $query->whereNull('status')
                        ->orWhere('status', '')
                        ->orWhere('status', DocumentStatus::New->value);
                })
                ->update([
                    'status' => DocumentStatus::NotNeeded->value,
                    'status_changed_at' => now(),
                    'updated_at' => now(),
                ]);

            return;
        }

        if (! $reopenWhenWorkflowRequired) {
            return;
        }

        self::openDocuments($type)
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

    /**
     * @return \Illuminate\Database\Query\Builder
     */
    private static function openDocuments(DocumentType $type)
    {
        return DB::table('documents')
            ->where('document_type_id', $type->getKey())
            ->where('flag_approved', false)
            ->where(function ($query): void {
                $query->whereNull('signature_mark')
                    ->orWhereNotIn('signature_mark', [
                        DocumentSignatureMark::Physical->value,
                        DocumentSignatureMark::Electronic->value,
                    ]);
            });
    }
}
