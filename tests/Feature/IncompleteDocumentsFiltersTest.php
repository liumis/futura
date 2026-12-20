<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\IncompleteDocuments;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class IncompleteDocumentsFiltersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{0: User, 1: Document, 2: Document}
     */
    private function seedIncompleteDocuments(): array
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['name' => 'Admin', 'surname' => 'User']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $author = User::factory()->create(['name' => 'Deividas', 'surname' => 'Arman']);
        $other = User::factory()->create(['name' => 'Kristina', 'surname' => 'Arman']);
        $approver = User::factory()->create(['name' => 'Liudas', 'surname' => 'Petraitis']);

        $contract = DocumentType::query()->create([
            'name' => 'Contract',
            'signature_required' => true,
        ]);
        $order = DocumentType::query()->create([
            'name' => 'Order',
            'approval_required' => true,
        ]);

        $awaitingNamed = Document::query()->create([
            'document_date' => '2026-03-10',
            'uploaded_on' => '2026-03-10',
            'name' => 'Named approval doc',
            'document_type_id' => $contract->getKey(),
            'user_uploaded_id' => $author->getKey(),
            'flag_approved' => false,
        ]);
        DB::table('document_approvers')->insert([
            'document_id' => $awaitingNamed->getKey(),
            'user_id' => $approver->getKey(),
            'approved_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $manual = Document::query()->create([
            'document_date' => '2026-06-01',
            'uploaded_on' => '2026-06-01',
            'name' => 'Manual approval doc',
            'document_type_id' => $order->getKey(),
            'user_uploaded_id' => $other->getKey(),
            'flag_approved' => false,
        ]);

        Document::query()->create([
            'document_date' => '2026-06-15',
            'uploaded_on' => '2026-06-15',
            'name' => 'Already approved',
            'document_type_id' => $contract->getKey(),
            'user_uploaded_id' => $author->getKey(),
            'flag_approved' => true,
        ]);

        return [$admin, $awaitingNamed, $manual];
    }

    public function test_lists_incomplete_documents_with_missing_approver_tooltip(): void
    {
        [$admin, $awaitingNamed, $manual] = $this->seedIncompleteDocuments();

        $this->assertSame('Awaiting confirmation', $awaitingNamed->fresh()->statusLabel());
        $this->assertSame(['Liudas Petraitis'], $awaitingNamed->fresh()->pendingApproverLabels());
        $this->assertSame('Awaiting approval / signature', $manual->fresh()->statusLabel());

        Livewire::actingAs($admin)
            ->test(IncompleteDocuments::class)
            ->assertOk()
            ->assertSee('Document type')
            ->assertSee('Author')
            ->assertSee('Exact date')
            ->assertSee('From')
            ->assertSee('Until')
            ->assertCanSeeTableRecords([$awaitingNamed, $manual])
            ->assertSee('Liudas Petraitis')
            ->assertSee('Missing approval from: Liudas Petraitis');
    }

    public function test_filters_by_document_type(): void
    {
        [$admin, $awaitingNamed, $manual] = $this->seedIncompleteDocuments();

        Livewire::actingAs($admin)
            ->test(IncompleteDocuments::class)
            ->filterTable('document_type_id', (string) $awaitingNamed->document_type_id)
            ->assertCanSeeTableRecords([$awaitingNamed])
            ->assertCanNotSeeTableRecords([$manual]);
    }

    public function test_filters_by_author(): void
    {
        [$admin, $awaitingNamed, $manual] = $this->seedIncompleteDocuments();

        Livewire::actingAs($admin)
            ->test(IncompleteDocuments::class)
            ->filterTable('user_uploaded_id', (string) $manual->user_uploaded_id)
            ->assertCanSeeTableRecords([$manual])
            ->assertCanNotSeeTableRecords([$awaitingNamed]);
    }

    public function test_filters_by_status_pending_approval_and_manual(): void
    {
        [$admin, $awaitingNamed, $manual] = $this->seedIncompleteDocuments();

        Livewire::actingAs($admin)
            ->test(IncompleteDocuments::class)
            ->filterTable('workflow_status', 'pending_approval')
            ->assertCanSeeTableRecords([$awaitingNamed])
            ->assertCanNotSeeTableRecords([$manual]);

        Livewire::actingAs($admin)
            ->test(IncompleteDocuments::class)
            ->filterTable('workflow_status', 'manual')
            ->assertCanSeeTableRecords([$manual])
            ->assertCanNotSeeTableRecords([$awaitingNamed]);
    }

    public function test_filters_by_exact_date_and_date_range(): void
    {
        [$admin, $awaitingNamed, $manual] = $this->seedIncompleteDocuments();

        Livewire::actingAs($admin)
            ->test(IncompleteDocuments::class)
            ->filterTable('document_date', ['on' => '2026-03-10'])
            ->assertCanSeeTableRecords([$awaitingNamed])
            ->assertCanNotSeeTableRecords([$manual])
            ->call('removeTableFilters')
            ->filterTable('document_date_range', [
                'from' => '2026-06-01',
                'until' => '2026-06-30',
            ])
            ->assertCanSeeTableRecords([$manual])
            ->assertCanNotSeeTableRecords([$awaitingNamed]);
    }
}
