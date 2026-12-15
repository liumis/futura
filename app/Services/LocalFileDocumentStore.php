<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\SharepointSetting;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Stores a file from disk as an approved Document (SharePoint when ready).
 * Re-running with the same type + name updates the existing document.
 */
final class LocalFileDocumentStore
{
    public static function store(
        string $absolutePath,
        string $typeName,
        string $name,
        string $documentDate,
        string $fileName,
        bool $replaceExisting = false,
    ): Document {
        $binary = is_file($absolutePath) ? (string) file_get_contents($absolutePath) : '';
        if ($binary === '') {
            throw new RuntimeException('File not found or empty: '.$absolutePath);
        }

        $type = DocumentType::query()->firstOrCreate(
            ['name' => $typeName],
            ['group_by_year' => true],
        );
        $actorId = auth()->id() ?? User::query()->orderBy('id')->value('id');
        $relative = 'documents/imports/'.$fileName;
        $hash = hash('sha256', $binary);

        Storage::disk('public')->put($relative, $binary);

        $document = Document::query()
            ->where('document_type_id', $type->getKey())
            ->where('name', $name)
            ->first() ?? new Document;

        // Uploads are refused for approved documents, so approve only after SharePoint.
        $document->forceFill([
            'document_date' => $documentDate,
            'name' => $name,
            'document_type_id' => $type->getKey(),
            'file_path' => $relative,
            'user_uploaded_id' => $document->user_uploaded_id ?? $actorId,
            'flag_approved' => false,
            'content_hash' => $hash,
            'pdf_hash' => $hash,
            ...($replaceExisting ? ['sharepoint_files' => []] : []),
        ])->save();

        if (SharepointSetting::instance()->isReady()) {
            try {
                SharepointDocumentUploader::uploadIfReady($document->fresh(['documentType']));
            } catch (Throwable $exception) {
                Log::warning('Document SharePoint upload failed', [
                    'document_id' => $document->getKey(),
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        $document = $document->fresh(['documentType']);
        $document->forceFill([
            'flag_approved' => true,
            'user_approved_id' => $document->user_approved_id ?? $actorId,
            'approval_date' => $document->approval_date ?? now(),
        ])->save();

        return $document;
    }
}
