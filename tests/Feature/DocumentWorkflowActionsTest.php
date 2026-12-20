<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Documents\Pages\ListDocuments;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentWorkflowActionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_sign_action_asks_for_signers_and_approvals_action_asks_only_for_approvers(): void
    {
        Storage::fake('public');

        $admin = $this->admin();
        $colleague = User::factory()->create(['name' => 'Kristina', 'surname' => 'Arman']);
        $document = $this->documentWithFile('Lease');

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->assertTableActionVisible('sign', $document)
            ->assertTableActionEnabled('sign', $document)
            ->assertTableActionVisible('approvals', $document)
            ->assertTableActionEnabled('approvals', $document)
            ->mountTableAction('sign', $document)
            ->assertTableActionDataSet([
                'signer_user_ids' => [$admin->getKey()],
            ])
            ->unmountTableAction()
            ->mountTableAction('approvals', $document)
            ->assertTableActionDataSet([
                'approver_user_ids' => [],
            ])
            ->setTableActionData([
                'approver_user_ids' => [$colleague->getKey()],
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified();

        $this->assertTrue(
            $document->approvers()->where('users.id', $colleague->getKey())->wherePivotNull('approved_at')->exists()
        );
        $this->assertFalse($document->fresh()->awaitsDokobitSignature());
    }

    public function test_sign_action_is_disabled_without_a_file_and_approvals_stays_available(): void
    {
        $admin = $this->admin();
        $document = $this->document('Draft');

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->assertTableActionVisible('sign', $document)
            ->assertTableActionDisabled('sign', $document)
            ->assertTableActionVisible('approvals', $document)
            ->assertTableActionEnabled('approvals', $document);
    }

    private function admin(): User
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['name' => 'Admin', 'surname' => 'User']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $admin;
    }

    private function document(string $name): Document
    {
        $type = DocumentType::query()->firstOrCreate(
            ['name' => 'Contract'],
            ['signature_required' => true, 'approval_required' => false],
        );

        return Document::query()->create([
            'document_date' => '2026-12-20',
            'uploaded_on' => '2026-12-20',
            'name' => $name,
            'document_type_id' => $type->getKey(),
        ]);
    }

    private function documentWithFile(string $name): Document
    {
        $document = $this->document($name);
        $document->forceFill(['file_path' => 'documents/lease.pdf'])->save();
        Storage::disk('public')->put('documents/lease.pdf', '%PDF-1.4 lease');

        return $document->fresh();
    }
}
