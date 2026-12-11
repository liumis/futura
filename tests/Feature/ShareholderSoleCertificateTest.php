<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Shareholder;
use App\Models\User;
use App\Services\ShareholderCertificateDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ShareholderSoleCertificateTest extends TestCase
{
    use RefreshDatabase;

    public function test_make_sole_shareholder_deletes_others_and_sets_100_percent(): void
    {
        $primary = Shareholder::query()->create([
            'name' => 'Mayur Uniquoters Corp',
            'shareholder_percentage' => 60,
        ]);
        Shareholder::query()->create([
            'name' => 'Other Holder',
            'shareholder_percentage' => 40,
        ]);

        $primary->makeSoleShareholder(deleteOthers: true);

        $this->assertSame(1, Shareholder::query()->count());
        $this->assertSame(100.0, (float) $primary->fresh()->shareholder_percentage);
        $this->assertFalse(Shareholder::query()->where('name', 'Other Holder')->exists());
    }

    public function test_attach_certificate_creates_document_and_links_shareholder(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $shareholder = Shareholder::query()->create([
            'name' => 'Mayur Uniquoters Corp',
            'company_code' => '47-2461500',
            'certificate_number' => '002',
            'shareholder_percentage' => 100,
        ]);

        $tmp = tempnam(sys_get_temp_dir(), 'cert');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, '%PDF-1.4 fake certificate');

        $document = ShareholderCertificateDocumentService::attachFromLocalPath(
            $shareholder,
            $tmp,
            $user,
        );

        @unlink($tmp);

        $this->assertInstanceOf(Document::class, $document);
        $this->assertTrue($document->flag_approved);
        $this->assertSame(
            ShareholderCertificateDocumentService::DOCUMENT_TYPE,
            DocumentType::query()->find($document->document_type_id)?->name,
        );
        $this->assertSame($document->getKey(), $shareholder->fresh()->share_certificate_document_id);
        $this->assertTrue(Storage::disk('public')->exists((string) $document->file_path));
        $this->assertStringContainsString('Mayur Uniquoters Corp', (string) $document->name);
        $this->assertStringContainsString('#002', (string) $document->name);
    }
}
