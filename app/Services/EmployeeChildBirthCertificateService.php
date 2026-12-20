<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\EmployeeChild;
use App\Models\SharepointSetting;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Birth certificate scans for employee children — stored on SharePoint as Documents.
 */
final class EmployeeChildBirthCertificateService
{
    public const DOCUMENT_TYPE = 'Gimimo liudijimas';

    /**
     * @var list<string>
     */
    public const ACCEPTED_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png'];

    public static function attachFromLocalPath(
        EmployeeChild $child,
        string $absolutePath,
        ?User $actor = null,
    ): Document {
        if (! is_file($absolutePath)) {
            throw new RuntimeException('Birth certificate file not found: '.$absolutePath);
        }

        $binary = (string) file_get_contents($absolutePath);
        if ($binary === '') {
            throw new RuntimeException('Birth certificate file is empty.');
        }

        $extension = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION) ?: 'pdf');
        if (! in_array($extension, self::ACCEPTED_EXTENSIONS, true)) {
            throw new RuntimeException('Birth certificate must be PDF, JPEG, or PNG.');
        }

        $child->loadMissing('employee');
        $employee = $child->employee;
        $employeeName = $employee?->fullName() ?: ('Employee #'.$child->employee_id);
        $birthdate = $child->birthdate?->toDateString() ?? 'unknown';

        $type = DocumentType::query()->firstOrCreate(
            ['name' => self::DOCUMENT_TYPE],
            [
                'group_by_year' => true,
                'signature_required' => true,
                'approval_required' => false,
            ],
        );

        $baseName = sprintf('Gimimo liudijimas — %s — %s', $employeeName, $birthdate);
        $safeFile = Str::slug(pathinfo(basename($absolutePath), PATHINFO_FILENAME) ?: 'gimimo-liudijimas', '-');
        $fileName = $safeFile.'.'.$extension;
        $relative = 'documents/birth-certificates/'.$child->getKey().'/'.$fileName;

        Storage::disk('public')->put($relative, $binary);

        $hash = hash('sha256', $binary);
        $existing = $child->birthCertificateDocument;

        if ($existing instanceof Document) {
            $existing->forceFill([
                'document_date' => $child->birthdate?->toDateString() ?? now()->toDateString(),
                'name' => $baseName,
                'document_type_id' => $type->getKey(),
                'file_path' => $relative,
                'content_hash' => $hash,
                'pdf_hash' => $extension === 'pdf' ? $hash : $existing->pdf_hash,
                'user_uploaded_id' => $actor?->getKey() ?? $existing->user_uploaded_id,
            ])->save();

            $document = $existing->fresh(['documentType']);
        } else {
            $document = Document::query()->create([
                'document_date' => $child->birthdate?->toDateString() ?? now()->toDateString(),
                'name' => $baseName,
                'document_type_id' => $type->getKey(),
                'file_path' => $relative,
                'user_uploaded_id' => $actor?->getKey(),
                'flag_approved' => true,
                'approval_date' => now(),
                'user_approved_id' => $actor?->getKey(),
                'content_hash' => $hash,
                'pdf_hash' => $extension === 'pdf' ? $hash : null,
            ]);
        }

        self::publishToSharepoint($document);

        $child->forceFill([
            'birth_certificate_document_id' => $document->getKey(),
        ])->save();

        ActivityLogger::logReportGenerated('Employee child birth certificate', 'scan', $child, [
            'document_id' => $document->getKey(),
            'employee_id' => $child->employee_id,
            'file_name' => $fileName,
        ]);

        return $document->fresh(['documentType']);
    }

    public static function publishToSharepoint(Document $document): void
    {
        if (! SharepointSetting::instance()->isReady()) {
            throw new RuntimeException('SharePoint must be enabled and configured. Birth certificate scans are stored only on SharePoint.');
        }

        $relative = (string) ($document->file_path ?: '');
        if ($relative === '' || ! Storage::disk('public')->exists($relative)) {
            throw new RuntimeException('Birth certificate local file is missing before SharePoint upload.');
        }

        DocumentBinaryStore::ingestLocalUploads($document->fresh(['documentType']), [$relative], allowWhenLocked: true);
    }
}
