<?php

namespace Tests\Feature;

use App\Enums\DocumentTypeRequiredSigner;
use App\Enums\DocumentTypeWorkflowMode;
use App\Filament\Admin\Resources\Documents\Pages\ListDocuments;
use App\Filament\Admin\Resources\DocumentTypes\DocumentTypeResource;
use App\Filament\Admin\Resources\DocumentTypes\Pages\CreateDocumentType;
use App\Filament\Admin\Resources\DocumentTypes\Pages\EditDocumentType;
use App\Filament\Admin\Resources\DocumentTypes\Pages\ListDocumentTypes;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentTypeListDoubleClickCellEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_document_types_list_supports_double_click_name_edit(): void
    {
        $this->actingAsAdmin();

        $type = DocumentType::query()->create([
            'name' => 'Darbo sutartis',
        ]);

        $html = Livewire::test(ListDocumentTypes::class)->html();
        $this->assertStringContainsString('data-ss-cell-field="name"', $html);
        $this->assertStringContainsString('data-ss-record-key="'.$type->getKey().'"', $html);

        Livewire::test(ListDocumentTypes::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'Darbo sutartis (LT)'], arguments: [
                'recordKey' => (string) $type->getKey(),
                'field' => 'name',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('Darbo sutartis (LT)', $type->fresh()?->name);
    }

    public function test_workflow_dropdown_and_signers_are_editable_inline_without_duplicates(): void
    {
        $this->actingAsAdmin();

        $type = DocumentType::query()->create([
            'name' => 'Atostogų prašymas',
            'signature_required' => true,
            'approval_required' => false,
            'required_signers' => [
                DocumentTypeRequiredSigner::Employee->value,
                DocumentTypeRequiredSigner::Manager->value,
                DocumentTypeRequiredSigner::Employee->value,
                DocumentTypeRequiredSigner::Manager->value,
            ],
        ]);

        $this->assertSame(
            [
                DocumentTypeRequiredSigner::Employee->value,
                DocumentTypeRequiredSigner::Manager->value,
            ],
            $type->fresh()?->required_signers,
        );
        $this->assertSame(
            ['Document author (employee)', 'Manager'],
            $type->fresh()?->requiredSignerLabels(),
        );
        $this->assertSame(DocumentTypeWorkflowMode::Signature, $type->fresh()?->workflowMode());

        $page = Livewire::test(ListDocumentTypes::class)
            ->assertOk()
            ->assertSee('Document author (employee), Manager')
            ->assertDontSee('Document author (employee), Manager, Document author (employee), Manager')
            ->assertSee('Workflow');

        $html = $page->html();
        $this->assertStringContainsString('data-ss-cell-field="required_signers"', $html);

        Livewire::test(ListDocumentTypes::class)
            ->callAction(
                'doubleClickCellEdit',
                [
                    'value' => [
                        DocumentTypeRequiredSigner::Employee->value,
                        DocumentTypeRequiredSigner::Accountant->value,
                    ],
                ],
                [
                    'recordKey' => (string) $type->getKey(),
                    'field' => 'required_signers',
                ],
            )
            ->assertHasNoActionErrors();

        $this->assertSame(
            [
                DocumentTypeRequiredSigner::Employee->value,
                DocumentTypeRequiredSigner::Accountant->value,
            ],
            $type->fresh()?->required_signers,
        );

        Livewire::test(ListDocumentTypes::class)
            ->call(
                'updateTableColumnState',
                'workflow_mode',
                (string) $type->getKey(),
                DocumentTypeWorkflowMode::None->value,
            )
            ->assertSuccessful();

        $fresh = $type->fresh();
        $this->assertSame(DocumentTypeWorkflowMode::None, $fresh?->workflowMode());
        $this->assertFalse((bool) $fresh?->signature_required);
        $this->assertFalse((bool) $fresh?->approval_required);
        $this->assertSame(
            [
                DocumentTypeRequiredSigner::Employee->value,
                DocumentTypeRequiredSigner::Accountant->value,
            ],
            $fresh?->required_signers,
        );

        Livewire::test(ListDocumentTypes::class)
            ->call(
                'updateTableColumnState',
                'workflow_mode',
                (string) $type->getKey(),
                DocumentTypeWorkflowMode::Approval->value,
            )
            ->assertSuccessful();

        $fresh = $type->fresh();
        $this->assertSame(DocumentTypeWorkflowMode::Approval, $fresh?->workflowMode());
        $this->assertFalse((bool) $fresh?->signature_required);
        $this->assertTrue((bool) $fresh?->approval_required);
    }

    public function test_create_and_edit_forms_use_workflow_dropdown(): void
    {
        $this->actingAsAdmin();

        Livewire::test(CreateDocumentType::class)
            ->fillForm([
                'name' => 'Naujas tipas',
                'workflow_mode' => DocumentTypeWorkflowMode::Approval->value,
                'required_signers' => [
                    DocumentTypeRequiredSigner::Manager->value,
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $type = DocumentType::query()->where('name', 'Naujas tipas')->first();
        $this->assertNotNull($type);
        $this->assertSame(DocumentTypeWorkflowMode::Approval, $type->workflowMode());
        $this->assertFalse((bool) $type->signature_required);
        $this->assertTrue((bool) $type->approval_required);
        $this->assertSame(
            [DocumentTypeRequiredSigner::Manager->value],
            $type->required_signers,
        );

        Livewire::test(EditDocumentType::class, ['record' => $type->getKey()])
            ->assertFormSet([
                'workflow_mode' => DocumentTypeWorkflowMode::Approval->value,
            ])
            ->fillForm([
                'workflow_mode' => DocumentTypeWorkflowMode::Signature->value,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $type->refresh();
        $this->assertSame(DocumentTypeWorkflowMode::Signature, $type->workflowMode());
        $this->assertTrue((bool) $type->signature_required);
        $this->assertFalse((bool) $type->approval_required);
    }

    public function test_documents_count_links_to_documents_list_filtered_by_type(): void
    {
        $this->actingAsAdmin();

        $type = DocumentType::query()->create(['name' => 'Komandiruotė']);
        $other = DocumentType::query()->create(['name' => 'Kita']);

        $tripDoc = Document::query()->create([
            'document_date' => '2026-12-01',
            'uploaded_on' => '2026-12-01',
            'name' => 'Trip order',
            'document_type_id' => $type->getKey(),
        ]);
        $otherDoc = Document::query()->create([
            'document_date' => '2026-12-02',
            'uploaded_on' => '2026-12-02',
            'name' => 'Other file',
            'document_type_id' => $other->getKey(),
        ]);

        $url = DocumentTypeResource::documentsListUrl($type);
        $this->assertStringContainsString('type='.$type->getKey(), $url);

        Livewire::test(ListDocumentTypes::class)
            ->assertOk()
            ->assertSee('Documents')
            ->assertSee((string) $type->documents()->count())
            ->assertSeeHtml(e($url));

        Livewire::test(ListDocuments::class, ['documentTypeId' => (string) $type->getKey()])
            ->assertOk()
            ->assertCanSeeTableRecords([$tripDoc])
            ->assertCanNotSeeTableRecords([$otherDoc]);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-document-types-cell@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
