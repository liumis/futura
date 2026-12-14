<?php

namespace Tests\Unit;

use App\Services\BusinessTripDocumentService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BusinessTripDocumentServiceTest extends TestCase
{
    public function test_ensure_document_type_creates_komandiruote(): void
    {
        $this->refreshDatabase();

        $type = BusinessTripDocumentService::ensureDocumentTypeExists();

        $this->assertSame(BusinessTripDocumentService::DOCUMENT_TYPE_NAME, $type->name);
        $this->assertTrue((bool) $type->group_by_year);

        $again = BusinessTripDocumentService::ensureDocumentTypeExists();
        $this->assertSame($type->getKey(), $again->getKey());
    }

    public function test_normalize_upload_paths_from_string_and_array(): void
    {
        $paths = BusinessTripDocumentService::normalizeUploadPaths([
            'business-trip-uploads/a.pdf',
            'storage/business-trip-uploads/b.pdf',
            '',
            null,
        ]);

        $this->assertSame([
            'business-trip-uploads/a.pdf',
            'business-trip-uploads/b.pdf',
        ], $paths);
    }

    public function test_upload_preview_files_include_pdf_and_image_urls(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('business-trip-uploads/ticket.pdf', '%PDF-1.4');
        Storage::disk('public')->put('business-trip-uploads/receipt.png', 'png');

        $files = BusinessTripDocumentService::uploadPreviewFiles([
            'business-trip-uploads/ticket.pdf',
            'business-trip-uploads/receipt.png',
            'business-trip-uploads/missing.pdf',
        ]);

        $this->assertSame(['ticket.pdf', 'receipt.png'], array_column($files, 'name'));
        $this->assertSame(['pdf', 'image'], array_column($files, 'kind'));
        $this->assertStringContainsString('ticket.pdf', $files[0]['url']);
    }

    private function refreshDatabase(): void
    {
        $this->artisan('migrate', ['--force' => true]);
    }
}
