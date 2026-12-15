<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Shareholders\Pages\EditShareholder;
use App\Filament\Admin\Resources\Shareholders\Pages\ListShareholders;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Shareholder;
use App\Models\SharepointSetting;
use App\Models\User;
use App\Services\ShareholderCertificateDocumentService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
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
            'certificate_issued_at' => '2024-10-01',
            'shares_count' => 100,
            'share_nominal_value' => 10,
            'shareholder_percentage' => 100,
        ]);

        $tmp = tempnam(sys_get_temp_dir(), 'cert');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, '%PDF-1.4 fake certificate');

        $document = ShareholderCertificateDocumentService::attachFromLocalPath(
            $shareholder,
            $tmp,
            $user,
            null,
            '2024-10-01',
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
        $this->assertSame('2024-10-01', optional($document->document_date)?->toDateString());
    }

    public function test_certificate_icon_links_to_the_sharepoint_file(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-shareholders@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $shareholder = Shareholder::query()->create([
            'name' => 'Mayur Uniquoters Corp',
            'shareholder_percentage' => 100,
        ]);
        $type = DocumentType::query()->create(['name' => 'Akcijų sertifikatas']);
        $document = Document::query()->create([
            'document_date' => '2024-10-01',
            'name' => 'Akcijų sertifikatas — Mayur Uniquoters Corp #002',
            'document_type_id' => $type->getKey(),
            'flag_approved' => true,
            'sharepoint_web_url' => 'https://contoso.sharepoint.com/sites/futura/cert-002.pdf',
        ]);
        $shareholder->forceFill([
            'share_certificate_document_id' => $document->getKey(),
        ])->save();

        $html = Livewire::test(ListShareholders::class)
            ->assertOk()
            ->assertSee('https://contoso.sharepoint.com/sites/futura/cert-002.pdf')
            ->assertSeeHtml('target="_blank"')
            ->html();

        $this->assertStringNotContainsString('fi-clickable', $html);
        $this->assertStringContainsString('data-ss-cell-field="name"', $html);
        $this->assertStringContainsString('data-ss-cell-field="company_code"', $html);
        $this->assertStringContainsString('data-ss-cell-field="certificate_number"', $html);
        $this->assertStringContainsString('data-ss-cell-field="email"', $html);

        Livewire::test(EditShareholder::class, ['record' => $shareholder->getKey()])
            ->assertOk()
            ->assertSee('https://contoso.sharepoint.com/sites/futura/cert-002.pdf')
            ->assertSeeHtml('target="_blank"');

        Livewire::test(ListShareholders::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'Mayur Updated'], arguments: [
                'recordKey' => (string) $shareholder->getKey(),
                'field' => 'name',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('Mayur Updated', $shareholder->fresh()?->name);
    }

    public function test_an_approved_certificate_is_still_published_to_sharepoint(): void
    {
        Storage::fake('public');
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
        Http::fake([
            'login.microsoftonline.com/*' => Http::response([
                'access_token' => 'token',
                'expires_in' => 3600,
            ], 200),
            'graph.microsoft.com/*' => Http::response([
                'id' => 'item-1',
                'webUrl' => 'https://contoso.sharepoint.com/sites/docs/cert-002.pdf',
            ], 200),
        ]);

        $shareholder = Shareholder::query()->create([
            'name' => 'Mayur Uniquoters Corp',
            'certificate_number' => '002',
            'shareholder_percentage' => 100,
        ]);
        $tmp = tempnam(sys_get_temp_dir(), 'cert');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, '%PDF-1.4 fake certificate');

        $document = ShareholderCertificateDocumentService::attachFromLocalPath($shareholder, $tmp);
        @unlink($tmp);

        $this->assertTrue($document->flag_approved);
        $this->assertSame(
            'https://contoso.sharepoint.com/sites/docs/cert-002.pdf',
            $document->fresh()->sharepointViewUrl(),
        );
    }

    public function test_seed_pdf_snapshot_exists_for_migration(): void
    {
        $this->assertFileExists(database_path('data/akciju-sertifikatas-002.pdf'));
        $this->assertGreaterThan(1000, filesize(database_path('data/akciju-sertifikatas-002.pdf')));
    }
}
