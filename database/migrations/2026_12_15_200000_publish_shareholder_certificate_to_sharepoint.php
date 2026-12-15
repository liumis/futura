<?php

use App\Models\Document;
use App\Models\Shareholder;
use App\Services\ShareholderCertificateDocumentService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * The certificate is saved as an approved document, so the first upload was skipped.
 * Publish the linked PDF to SharePoint so the shareholder screens can open it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        Shareholder::query()
            ->whereNotNull('share_certificate_document_id')
            ->with('shareCertificateDocument')
            ->each(function (Shareholder $shareholder): void {
                $document = $shareholder->shareCertificateDocument;
                if (! $document instanceof Document || $document->sharepointViewUrl() !== null) {
                    return;
                }

                try {
                    ShareholderCertificateDocumentService::publishToSharepoint($document);
                } catch (Throwable $exception) {
                    Log::warning('Shareholder certificate was not published to SharePoint', [
                        'shareholder_id' => $shareholder->getKey(),
                        'document_id' => $document->getKey(),
                        'message' => $exception->getMessage(),
                    ]);
                }
            });
    }

    public function down(): void
    {
        // The SharePoint file stays. Removing it would delete the certificate.
    }
};
