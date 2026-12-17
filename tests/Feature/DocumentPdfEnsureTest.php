<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentType;
use App\Models\SharepointSetting;
use App\Services\DocumentPdfEnsure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class DocumentPdfEnsureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SharepointSetting::instance()->update([
            'is_enabled' => true,
            'tenant_id' => 'tenant',
            'client_id' => 'client',
            'client_secret' => 'secret',
            'site_id' => 'site-1',
            'drive_id' => 'drive-1',
            'site_url' => 'https://contoso.sharepoint.com/sites/docs',
            'root_folder_path' => 'SS Documents',
        ]);
    }

    public function test_leaves_pdf_documents_unchanged(): void
    {
        Http::fake();

        $type = DocumentType::query()->create(['name' => 'Policy']);
        $document = Document::query()->create([
            'document_date' => '2026-03-15',
            'name' => 'Already PDF',
            'document_type_id' => $type->getKey(),
            'sharepoint_item_id' => 'pdf-item',
            'sharepoint_path' => 'documents/Policy/already.pdf',
            'sharepoint_web_url' => 'https://sharepoint.example/already.pdf',
            'sharepoint_files' => [[
                'name' => 'already.pdf',
                'path' => 'documents/Policy/already.pdf',
                'item_id' => 'pdf-item',
                'web_url' => 'https://sharepoint.example/already.pdf',
            ]],
            'flag_approved' => false,
        ]);

        $result = DocumentPdfEnsure::ensure($document);

        $this->assertSame('pdf-item', $result->sharepoint_item_id);
        Http::assertNothingSent();
    }

    public function test_promotes_existing_pdf_copy_without_reconverting(): void
    {
        Http::fake();

        $type = DocumentType::query()->create(['name' => 'Policy']);
        $document = Document::query()->create([
            'document_date' => '2026-03-15',
            'name' => 'Word with PDF',
            'document_type_id' => $type->getKey(),
            'sharepoint_item_id' => 'docx-item',
            'sharepoint_path' => 'documents/Policy/memo.docx',
            'sharepoint_web_url' => 'https://sharepoint.example/memo.docx',
            'sharepoint_files' => [
                [
                    'name' => 'memo.docx',
                    'path' => 'documents/Policy/memo.docx',
                    'item_id' => 'docx-item',
                    'web_url' => 'https://sharepoint.example/memo.docx',
                ],
                [
                    'name' => 'memo.pdf',
                    'path' => 'documents/Policy/memo.pdf',
                    'item_id' => 'pdf-item',
                    'web_url' => 'https://sharepoint.example/memo.pdf',
                ],
            ],
            'flag_approved' => false,
        ]);

        $result = DocumentPdfEnsure::ensure($document);

        $this->assertSame('pdf-item', $result->sharepoint_item_id);
        $this->assertSame('documents/Policy/memo.pdf', $result->sharepoint_path);
        Http::assertNothingSent();
    }

    public function test_converts_docx_via_graph_and_keeps_original(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, 'login.microsoftonline.com')) {
                return Http::response(['access_token' => 'token', 'expires_in' => 3600], 200);
            }

            if (str_contains($url, '/items/docx-item?') || str_contains($url, '/items/docx-item&')) {
                return Http::response([
                    'id' => 'docx-item',
                    'name' => 'memo.docx',
                    'size' => 1200,
                    'webUrl' => 'https://sharepoint.example/memo.docx',
                ], 200);
            }

            if (str_contains($url, '/items/docx-item/content?format=pdf')) {
                return Http::response(null, 302, [
                    'Location' => 'https://cdn.example/converted.pdf',
                ]);
            }

            if ($url === 'https://cdn.example/converted.pdf') {
                return Http::response('%PDF-1.4 converted', 200);
            }

            if ($request->method() === 'PUT' && str_contains($url, '/content')) {
                return Http::response([
                    'id' => 'pdf-new',
                    'name' => 'memo.pdf',
                    'webUrl' => 'https://sharepoint.example/memo.pdf',
                ], 200);
            }

            if ($request->method() === 'GET' && str_contains($url, '/root:')) {
                return Http::response([
                    'id' => 'folder-1',
                    'webUrl' => 'https://sharepoint.example/folder',
                ], 200);
            }

            return Http::response(['id' => 'fallback'], 200);
        });

        $type = DocumentType::query()->create(['name' => 'Policy']);
        $document = Document::query()->create([
            'document_date' => '2026-03-15',
            'name' => 'Memo',
            'document_type_id' => $type->getKey(),
            'sharepoint_item_id' => 'docx-item',
            'sharepoint_path' => 'SS Documents/documents/Policy/memo.docx',
            'sharepoint_web_url' => 'https://sharepoint.example/memo.docx',
            'sharepoint_files' => [[
                'name' => 'memo.docx',
                'path' => 'SS Documents/documents/Policy/memo.docx',
                'item_id' => 'docx-item',
                'web_url' => 'https://sharepoint.example/memo.docx',
            ]],
            'flag_approved' => false,
        ]);

        $result = DocumentPdfEnsure::ensure($document);

        $this->assertSame('pdf-new', $result->sharepoint_item_id);
        $this->assertNotNull($result->pdf_hash);
        $this->assertCount(2, $result->sharepoint_files ?? []);

        $names = collect($result->sharepoint_files)->pluck('name')->all();
        $this->assertContains('memo.docx', $names);
        $this->assertTrue(collect($names)->contains(fn (string $name): bool => str_ends_with(strtolower($name), '.pdf')));
    }

    public function test_rejects_unsupported_extension(): void
    {
        Http::fake();

        $type = DocumentType::query()->create(['name' => 'Policy']);
        $document = Document::query()->create([
            'document_date' => '2026-03-15',
            'name' => 'Zip',
            'document_type_id' => $type->getKey(),
            'sharepoint_item_id' => 'zip-item',
            'sharepoint_path' => 'documents/Policy/archive.zip',
            'sharepoint_files' => [[
                'name' => 'archive.zip',
                'path' => 'documents/Policy/archive.zip',
                'item_id' => 'zip-item',
                'web_url' => 'https://sharepoint.example/archive.zip',
            ]],
            'flag_approved' => false,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot be converted automatically');

        DocumentPdfEnsure::ensure($document);
    }

    public function test_rejects_files_over_graph_convert_limit(): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response([
                'access_token' => 'token',
                'expires_in' => 3600,
            ], 200),
            'graph.microsoft.com/*/items/big-item*' => Http::response([
                'id' => 'big-item',
                'name' => 'big.docx',
                'size' => DocumentPdfEnsure::GRAPH_CONVERT_MAX_BYTES + 1,
            ], 200),
        ]);

        $type = DocumentType::query()->create(['name' => 'Policy']);
        $document = Document::query()->create([
            'document_date' => '2026-03-15',
            'name' => 'Big',
            'document_type_id' => $type->getKey(),
            'sharepoint_item_id' => 'big-item',
            'sharepoint_path' => 'documents/Policy/big.docx',
            'sharepoint_files' => [[
                'name' => 'big.docx',
                'path' => 'documents/Policy/big.docx',
                'item_id' => 'big-item',
                'web_url' => 'https://sharepoint.example/big.docx',
            ]],
            'flag_approved' => false,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('larger than 2 MB');

        DocumentPdfEnsure::ensure($document);
    }
}
