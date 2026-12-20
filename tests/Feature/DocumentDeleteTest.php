<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Documents\Pages\EditDocument;
use App\Filament\Admin\Resources\Documents\Pages\ListDocuments;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentDeleteTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_delete_moves_the_document_to_deleted_and_keeps_the_file(): void
    {
        $manager = $this->userWithRole('manager');
        $document = $this->document('Lease agreement', 'documents/lease.pdf');

        Livewire::actingAs($manager)
            ->test(ListDocuments::class)
            ->callTableAction(DeleteAction::class, $document)
            ->assertHasNoTableActionErrors();

        $document->refresh();
        $this->assertTrue($document->trashed());
        $this->assertSame('documents/lease.pdf', $document->file_path);
        $this->assertNotNull(Document::withTrashed()->find($document->getKey()));
    }

    public function test_manager_cannot_permanently_delete_a_deleted_document(): void
    {
        $manager = $this->userWithRole('manager');
        $document = $this->document('Old lease', 'documents/old-lease.pdf');
        $document->delete();

        Livewire::actingAs($manager)
            ->test(ListDocuments::class)
            ->filterTable('trashed', false)
            ->assertTableActionHidden(ForceDeleteAction::class, $document);

        $this->assertNotNull(Document::withTrashed()->find($document->getKey()));
    }

    public function test_admin_can_permanently_delete_only_after_the_document_is_deleted(): void
    {
        $admin = $this->userWithRole('admin');
        $document = $this->document('Draft note');

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->assertTableActionHidden(ForceDeleteAction::class, $document)
            ->callTableAction(DeleteAction::class, $document)
            ->assertHasNoTableActionErrors();

        $document->refresh();
        $this->assertTrue($document->trashed());

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->filterTable('trashed', false)
            ->callTableAction(ForceDeleteAction::class, $document)
            ->assertHasNoTableActionErrors();

        $this->assertNull(Document::withTrashed()->find($document->getKey()));
    }

    public function test_edit_page_delete_moves_the_document_to_deleted(): void
    {
        $admin = $this->userWithRole('admin');
        $document = $this->document('Board minutes', 'documents/minutes.pdf');

        Livewire::actingAs($admin)
            ->test(EditDocument::class, ['record' => $document->getKey()])
            ->callAction(DeleteAction::class)
            ->assertHasNoActionErrors();

        $document->refresh();
        $this->assertTrue($document->trashed());
        $this->assertSame('documents/minutes.pdf', $document->file_path);
    }

    private function userWithRole(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $user;
    }

    private function document(string $name, ?string $filePath = null): Document
    {
        $type = DocumentType::query()->first()
            ?? DocumentType::query()->create([
                'name' => 'Contract',
                'signature_required' => true,
            ]);

        return Document::query()->create([
            'document_date' => '2026-03-01',
            'uploaded_on' => '2026-03-01',
            'name' => $name,
            'document_type_id' => $type->getKey(),
            'file_path' => $filePath,
        ]);
    }
}
