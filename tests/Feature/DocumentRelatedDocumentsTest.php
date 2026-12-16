<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Documents\Pages\EditDocument;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentRelatedDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_edit_form_can_attach_related_documents_via_autocomplete_select(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $type = DocumentType::query()->create(['name' => 'Įsakymas']);
        $main = Document::query()->create([
            'document_date' => '2026-12-01',
            'uploaded_on' => '2026-12-01',
            'name' => 'Main leave order',
            'document_type_id' => $type->getKey(),
            'user_uploaded_id' => $admin->getKey(),
            'flag_approved' => false,
        ]);
        $related = Document::query()->create([
            'document_date' => '2026-11-20',
            'uploaded_on' => '2026-11-20',
            'name' => 'Related leave request',
            'document_type_id' => $type->getKey(),
            'user_uploaded_id' => $admin->getKey(),
            'flag_approved' => false,
        ]);
        $other = Document::query()->create([
            'document_date' => '2026-10-01',
            'uploaded_on' => '2026-10-01',
            'name' => 'Unrelated contract',
            'document_type_id' => $type->getKey(),
            'user_uploaded_id' => $admin->getKey(),
            'flag_approved' => false,
        ]);

        $this->assertStringContainsString('Related leave request', $related->relatedDocumentsLabel());

        Livewire::actingAs($admin)
            ->test(EditDocument::class, ['record' => $main->getKey()])
            ->assertOk()
            ->assertSee('Related documents')
            ->fillForm([
                'relatedDocuments' => [$related->getKey()],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $main->refresh();
        $this->assertTrue($main->relatedDocuments->contains($related));
        $this->assertFalse($main->relatedDocuments->contains($other));
        $this->assertFalse($main->relatedDocuments->contains($main));
    }
}
