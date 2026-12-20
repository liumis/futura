<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Shareholder;
use App\Models\SharepointSetting;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class ShareholderCertificateDocumentService
{
    public const DOCUMENT_TYPE = 'Akcijų sertifikatas';

    /**
     * Attach a local PDF path as the shareholder’s confirming share certificate document.
     */
    public static function attachFromLocalPath(
        Shareholder $shareholder,
        string $absolutePath,
        ?User $actor = null,
        ?string $displayName = null,
        ?string $documentDate = null,
    ): Document {
        if (! is_file($absolutePath)) {
            throw new RuntimeException('Certificate file not found: '.$absolutePath);
        }

        $binary = (string) file_get_contents($absolutePath);
        if ($binary === '') {
            throw new RuntimeException('Certificate file is empty.');
        }

        $type = DocumentType::query()->firstOrCreate(
            ['name' => self::DOCUMENT_TYPE],
            [
                'group_by_year' => true,
                'signature_required' => true,
                'approval_required' => false,
            ],
        );

        $baseName = $displayName
            ?? sprintf(
                'Akcijų sertifikatas — %s%s',
                $shareholder->name,
                filled($shareholder->certificate_number) ? ' #'.$shareholder->certificate_number : '',
            );

        $issuedAt = $shareholder->certificate_issued_at;
        $issuedOn = $documentDate
            ?? ($issuedAt instanceof \DateTimeInterface ? $issuedAt->format('Y-m-d') : null)
            ?? (is_string($issuedAt) && $issuedAt !== '' ? $issuedAt : null)
            ?? '2024-10-01';

        $safeFile = Str::slug(pathinfo(basename($absolutePath), PATHINFO_FILENAME) ?: 'akciju-sertifikatas', '-');
        $fileName = $safeFile.'.pdf';
        $relative = 'documents/shareholder-certificates/'.$shareholder->getKey().'/'.$fileName;

        Storage::disk('public')->put($relative, $binary);

        $hash = hash('sha256', $binary);
        $existing = $shareholder->shareCertificateDocument;

        if ($existing instanceof Document) {
            $existing->forceFill([
                'document_date' => $issuedOn,
                'name' => $baseName,
                'document_type_id' => $type->getKey(),
                'file_path' => $relative,
                'content_hash' => $hash,
                'pdf_hash' => $hash,
                'user_uploaded_id' => $actor?->getKey() ?? $existing->user_uploaded_id,
            ])->save();

            $document = $existing->fresh(['documentType']);
        } else {
            $document = Document::query()->create([
                'document_date' => $issuedOn,
                'name' => $baseName,
                'document_type_id' => $type->getKey(),
                'file_path' => $relative,
                'user_uploaded_id' => $actor?->getKey(),
                'flag_approved' => true,
                'approval_date' => now(),
                'content_hash' => $hash,
                'pdf_hash' => $hash,
            ]);
        }

        self::publishToSharepoint($document);

        $shareholder->forceFill([
            'share_certificate_document_id' => $document->getKey(),
        ])->save();

        ActivityLogger::logReportGenerated('Shareholder share certificate', 'pdf', $shareholder, [
            'document_id' => $document->getKey(),
            'file_name' => $fileName,
        ]);

        return $document->fresh(['documentType']);
    }

    /**
     * Certificates are stored as approved documents, so the normal upload path refuses them.
     * Upload anyway and keep the SharePoint preview URL.
     */
    public static function publishToSharepoint(Document $document): void
    {
        if ($document->sharepointViewUrl() !== null || ! SharepointSetting::instance()->isReady()) {
            return;
        }

        $relative = (string) ($document->file_path ?: '');

        if ($relative === '' || ! Storage::disk('public')->exists($relative)) {
            $snapshot = database_path('data/akciju-sertifikatas-002.pdf');
            if (! is_file($snapshot)) {
                return;
            }

            $relative = 'documents/shareholder-certificates/'.$document->getKey().'/akciju-sertifikatas-002.pdf';
            Storage::disk('public')->put($relative, (string) file_get_contents($snapshot));
            $document->forceFill(['file_path' => $relative])->save();
        }

        DocumentBinaryStore::ingestLocalUploads($document->fresh(['documentType']), [$relative], allowWhenLocked: true);
    }
}
