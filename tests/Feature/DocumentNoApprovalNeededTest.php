<?php

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Filament\Admin\Resources\Documents\Pages\CreateDocument;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\DocumentNoApprovalNeeded;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentNoApprovalNeededTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_document_of_a_type_without_signature_or_approval_is_marked_not_needed(): void
    {
        $type = DocumentType::query()->create([
            'name' => 'Pardavimo sąskaita',
            'signature_required' => false,
            'approval_required' => false,
        ]);

        $document = Document::query()->create([
            'document_date' => '2026-12-20',
            'name' => 'Invoice 12',
            'document_type_id' => $type->getKey(),
            'status' => DocumentStatus::New->value,
        ]);

        $document->refresh();

        $this->assertSame(DocumentStatus::NotNeeded, $document->registryStatus());
        $this->assertFalse($document->isApproved());
        $this->assertNotNull($document->status_changed_at);
        $this->assertFalse(Document::query()->incomplete()->whereKey($document->getKey())->exists());
    }

    public function test_document_of_a_type_that_requires_signature_stays_new(): void
    {
        $type = DocumentType::query()->create([
            'name' => 'Contract',
            'signature_required' => true,
            'approval_required' => false,
        ]);

        $document = Document::query()->create([
            'document_date' => '2026-12-20',
            'name' => 'Lease',
            'document_type_id' => $type->getKey(),
            'status' => DocumentStatus::New->value,
        ]);

        $this->assertSame(DocumentStatus::New, $document->fresh()->registryStatus());
        $this->assertTrue(Document::query()->incomplete()->whereKey($document->getKey())->exists());
    }

    public function test_approved_document_is_left_approved(): void
    {
        $type = DocumentType::query()->create([
            'name' => 'Proforma',
            'signature_required' => false,
            'approval_required' => false,
        ]);
        $user = User::factory()->create();

        $document = Document::query()->create([
            'document_date' => '2026-12-20',
            'name' => 'Approved proforma',
            'document_type_id' => $type->getKey(),
            'flag_approved' => true,
            'user_approved_id' => $user->getKey(),
            'approval_date' => now(),
            'confirmed_ip' => '127.0.0.1',
            'status' => DocumentStatus::Approved->value,
        ]);

        $this->assertSame(DocumentStatus::Approved, $document->fresh()->registryStatus());
        $this->assertTrue($document->fresh()->isApproved());
    }

    public function test_auto_approved_document_of_a_type_without_workflow_is_marked_not_needed(): void
    {
        $type = DocumentType::query()->create([
            'name' => 'VDU skaičiavimas / Leave pay calculation',
            'signature_required' => false,
            'approval_required' => false,
        ]);
        $user = User::factory()->create();

        $document = Document::query()->create([
            'document_date' => '2026-12-20',
            'name' => 'VDU skaičiavimas — Žaneta Jocienė',
            'document_type_id' => $type->getKey(),
            'flag_approved' => true,
            'user_approved_id' => $user->getKey(),
            'approval_date' => now(),
            'status' => DocumentStatus::New->value,
        ]);

        $document->refresh();

        $this->assertSame(DocumentStatus::NotNeeded, $document->registryStatus());
        $this->assertFalse($document->isApproved());
        $this->assertNull($document->user_approved_id);
    }

    public function test_backfill_marks_existing_new_documents_that_were_auto_approved(): void
    {
        $type = DocumentType::query()->create([
            'name' => 'Proforma',
            'signature_required' => false,
            'approval_required' => false,
        ]);

        $documentId = Document::query()->create([
            'document_date' => '2026-12-18',
            'name' => 'VDU leftover',
            'document_type_id' => $type->getKey(),
            'status' => DocumentStatus::New->value,
        ])->getKey();

        Document::query()->whereKey($documentId)->update([
            'status' => DocumentStatus::New->value,
            'flag_approved' => true,
        ]);

        DocumentNoApprovalNeeded::syncAllOpenDocuments();

        $document = Document::query()->find($documentId);

        $this->assertNotNull($document);
        $this->assertSame(DocumentStatus::NotNeeded, $document->registryStatus());
        $this->assertFalse($document->isApproved());
    }

    public function test_switching_a_type_to_no_workflow_marks_its_open_documents(): void
    {
        $type = DocumentType::query()->create([
            'name' => 'Bank statement copy',
            'signature_required' => true,
            'approval_required' => false,
        ]);
        $document = Document::query()->create([
            'document_date' => '2026-12-20',
            'name' => 'Statement',
            'document_type_id' => $type->getKey(),
            'status' => DocumentStatus::New->value,
        ]);

        $this->assertSame(DocumentStatus::New, $document->fresh()->registryStatus());

        $type->applyWorkflowMode('none');

        $this->assertSame(DocumentStatus::NotNeeded, $document->fresh()->registryStatus());

        $type->applyWorkflowMode('signature');

        $this->assertSame(DocumentStatus::New, $document->fresh()->registryStatus());
    }

    public function test_create_form_saves_no_approval_needed_for_a_type_without_workflow(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $type = DocumentType::query()->create([
            'name' => 'Pardavimo sąskaita',
            'signature_required' => false,
            'approval_required' => false,
        ]);

        Livewire::actingAs($admin)
            ->test(CreateDocument::class)
            ->fillForm([
                'name' => 'Sales invoice',
                'document_type_id' => $type->getKey(),
                'document_date' => '2026-12-20',
                'uploaded_on' => '2026-12-20',
                'status' => DocumentStatus::New->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $document = Document::query()->where('name', 'Sales invoice')->first();

        $this->assertNotNull($document);
        $this->assertSame(DocumentStatus::NotNeeded, $document->registryStatus());
    }
}
