<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Ensure the document has a PDF suitable for confirm / Dokobit sign.
 * On first need: convert Office (etc.) via Microsoft Graph, keep original + PDF on SharePoint.
 */
final class DocumentPdfEnsure
{
    public const GRAPH_CONVERT_MAX_BYTES = 2 * 1024 * 1024;

    /**
     * Extensions Graph can convert to PDF.
     *
     * @var list<string>
     */
    public const CONVERTIBLE_EXTENSIONS = [
        'doc', 'docx', 'dot', 'dotx', 'dotm',
        'xls', 'xlsx', 'xlsm',
        'ppt', 'pptx', 'pps', 'ppsx',
        'odt', 'ods', 'odp',
        'rtf', 'html', 'htm', 'md', 'markdown',
        'eml', 'msg',
        'tif', 'tiff',
    ];

    /**
     * Make sure workflow operations use a PDF. Idempotent when already PDF.
     */
    public static function ensure(Document $document): Document
    {
        $document->loadMissing('documentType');

        if (! DocumentBinaryStore::hasFile($document)) {
            throw new RuntimeException('Document file is missing. Upload a file before confirm/sign.');
        }

        if (self::primaryLooksLikePdf($document)) {
            return $document;
        }

        $existingPdf = self::findPdfInSharepointFiles($document);
        if ($existingPdf !== null) {
            return DocumentBinaryStore::promotePdfPrimary($document, $existingPdf);
        }

        $fileName = DocumentBinaryStore::downloadFileName($document);
        $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));

        if ($extension === 'pdf') {
            return $document;
        }

        if ($extension === '' || ! in_array($extension, self::CONVERTIBLE_EXTENSIONS, true)) {
            throw new RuntimeException(
                'Confirm/sign requires a PDF. "'.$fileName.'" cannot be converted automatically — upload a PDF version.'
            );
        }

        $itemId = filled($document->sharepoint_item_id)
            ? (string) $document->sharepoint_item_id
            : null;

        if ($itemId === null) {
            throw new RuntimeException(
                'Document must be stored on SharePoint before it can be converted to PDF for confirm/sign.'
            );
        }

        $client = SharepointGraphClient::make();

        try {
            $meta = $client->getItem($itemId);
            $size = isset($meta['size']) ? (int) $meta['size'] : null;
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Could not read SharePoint file for PDF conversion: '.$exception->getMessage(),
                previous: $exception,
            );
        }

        if ($size !== null && $size > self::GRAPH_CONVERT_MAX_BYTES) {
            throw new RuntimeException(
                'File is larger than 2 MB, so SharePoint cannot convert it to PDF. Upload a PDF version of "'.$fileName.'".'
            );
        }

        try {
            $pdfBinary = $client->downloadItemContentAsPdf($itemId);
        } catch (Throwable $exception) {
            Log::warning('Document PDF conversion failed', [
                'document_id' => $document->getKey(),
                'item_id' => $itemId,
                'message' => $exception->getMessage(),
            ]);

            throw new RuntimeException(
                'Could not convert "'.$fileName.'" to PDF for confirm/sign: '.$exception->getMessage(),
                previous: $exception,
            );
        }

        $pdfName = (pathinfo($fileName, PATHINFO_FILENAME) ?: 'document').'.pdf';

        DocumentTypeRequiredPeopleApplier::withoutApplying(function () use ($document, $pdfBinary, $pdfName): void {
            DocumentBinaryStore::storeWorkflowPdf($document->fresh(['documentType']), $pdfBinary, $pdfName);
        });

        return $document->fresh(['documentType']);
    }

    public static function primaryLooksLikePdf(Document $document): bool
    {
        $name = DocumentBinaryStore::downloadFileName($document);
        if (str_ends_with(strtolower($name), '.pdf')) {
            return true;
        }

        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if ($extension !== '') {
            // Named non-PDF — do not download/sniff (avoids treating .docx as PDF).
            return false;
        }

        try {
            $binary = DocumentBinaryStore::getBinary($document);

            return str_starts_with($binary, '%PDF');
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{name?: string, path?: string, item_id?: ?string, web_url?: ?string}|null
     */
    public static function findPdfInSharepointFiles(Document $document): ?array
    {
        if (! is_array($document->sharepoint_files)) {
            return null;
        }

        foreach ($document->sharepoint_files as $file) {
            if (! is_array($file)) {
                continue;
            }

            $name = (string) ($file['name'] ?? '');
            if ($name === '' && filled($file['path'] ?? null)) {
                $name = basename(str_replace('\\', '/', (string) $file['path']));
            }

            if (! str_ends_with(strtolower($name), '.pdf')) {
                continue;
            }

            /** @var array{name?: string, path?: string, item_id?: ?string, web_url?: ?string} $result */
            $result = ['name' => $name];

            if (filled($file['path'] ?? null)) {
                $result['path'] = (string) $file['path'];
            }
            if (array_key_exists('item_id', $file)) {
                $result['item_id'] = filled($file['item_id']) ? (string) $file['item_id'] : null;
            }
            if (array_key_exists('web_url', $file)) {
                $result['web_url'] = filled($file['web_url']) ? (string) $file['web_url'] : null;
            }

            return $result;
        }

        return null;
    }
}
