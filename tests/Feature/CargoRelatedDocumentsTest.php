<?php

namespace Tests\Feature;

use App\Enums\CargoStatus;
use App\Filament\Admin\Resources\Cargos\Pages\CreateCargo;
use App\Filament\Admin\Resources\Cargos\Pages\EditCargo;
use App\Filament\Admin\Resources\Cargos\Pages\ListCargos;
use App\Models\Cargo;
use App\Models\Supplier;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CargoRelatedDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_normalize_related_documents_drops_invalid_rows(): void
    {
        $normalized = Cargo::normalizeRelatedDocuments([
            [
                'label' => 'SharePoint folder',
                'web_url' => 'https://contoso.sharepoint.com/sites/docs/Shared%20Documents/cargo-1',
            ],
            [
                'label' => '',
                'web_url' => 'not-a-url',
            ],
            [
                'label' => 'Missing URL',
                'web_url' => '',
            ],
            'skip-me',
        ]);

        $this->assertSame([
            [
                'label' => 'SharePoint folder',
                'web_url' => 'https://contoso.sharepoint.com/sites/docs/Shared%20Documents/cargo-1',
            ],
        ], $normalized);
    }

    public function test_admin_can_save_related_document_links_on_create_and_see_them_on_list(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Docs Supplier']);

        Livewire::test(CreateCargo::class)
            ->fillForm([
                'supplier_id' => $supplier->id,
                'status' => CargoStatus::Draft->value,
                'estimated_arrival' => now()->addWeek()->toDateString(),
                'related_documents' => [
                    [
                        'label' => 'SharePoint folder',
                        'web_url' => 'https://contoso.sharepoint.com/sites/docs/Shared%20Documents/cargo-1',
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $cargo = Cargo::query()->where('supplier_id', $supplier->id)->latest('id')->first();

        $this->assertNotNull($cargo);
        $this->assertSame([
            [
                'label' => 'SharePoint folder',
                'web_url' => 'https://contoso.sharepoint.com/sites/docs/Shared%20Documents/cargo-1',
            ],
        ], $cargo->relatedDocumentsList());

        Livewire::test(ListCargos::class)
            ->assertOk()
            ->assertSee('SharePoint folder')
            ->assertSee('Documents');

        $html = view('filament.admin.components.cargo-items-quick-view', [
            'cargo' => $cargo->fresh(['supplier']),
        ])->render();

        $this->assertStringContainsString('Related documents', $html);
        $this->assertStringContainsString('SharePoint folder', $html);
        $this->assertStringContainsString('contoso.sharepoint.com', $html);
    }

    public function test_admin_can_update_related_documents_on_edit(): void
    {
        $this->actingAsAdmin();

        $supplier = Supplier::query()->create(['name' => 'Edit Docs Supplier']);
        $cargo = Cargo::factory()->create([
            'supplier_id' => $supplier->id,
            'status' => CargoStatus::Ordered,
            'related_documents' => [
                [
                    'label' => 'Old link',
                    'web_url' => 'https://example.com/old',
                ],
            ],
        ]);

        Livewire::test(EditCargo::class, ['record' => $cargo->getKey()])
            ->assertOk()
            ->assertFormFieldExists('related_documents')
            ->fillForm([
                'related_documents' => [
                    [
                        'label' => 'CMR',
                        'web_url' => 'https://contoso.sharepoint.com/cmr.pdf',
                    ],
                    [
                        'label' => 'Packing list',
                        'web_url' => 'https://contoso.sharepoint.com/packing.xlsx',
                    ],
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $cargo->refresh();

        $this->assertCount(2, $cargo->relatedDocumentsList());
        $this->assertSame('CMR', $cargo->relatedDocumentsList()[0]['label']);
        $this->assertStringContainsString('CMR', (string) $cargo->relatedDocumentsInlineHtml());
        $this->assertStringContainsString('Packing list', (string) $cargo->relatedDocumentsInlineHtml());
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['email' => 'admin-cargo-related-docs@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
