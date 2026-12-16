<?php

namespace Tests\Feature;

use App\Enums\DocumentTypeRequiredSigner;
use App\Filament\Admin\Resources\DocumentTypes\Pages\ListDocumentTypes;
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

    public function test_signature_approval_toggles_and_signers_are_editable_inline_without_duplicates(): void
    {
        $this->actingAsAdmin();

        $type = DocumentType::query()->create([
            'name' => 'Atostogų prašymas',
            'signature_required' => true,
            'approval_required' => true,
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

        $page = Livewire::test(ListDocumentTypes::class)
            ->assertOk()
            ->assertSee('Document author (employee), Manager')
            ->assertDontSee('Document author (employee), Manager, Document author (employee), Manager');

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
            ->call('updateTableColumnState', 'approval_required', (string) $type->getKey(), false)
            ->call('updateTableColumnState', 'signature_required', (string) $type->getKey(), false)
            ->assertSuccessful();

        $this->assertFalse((bool) $type->fresh()?->approval_required);
        $this->assertFalse((bool) $type->fresh()?->signature_required);
        $this->assertNull($type->fresh()?->required_signers);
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
