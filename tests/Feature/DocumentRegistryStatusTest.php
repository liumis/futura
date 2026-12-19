<?php

namespace Tests\Feature;

use App\Enums\DocumentSignatureMark;
use App\Enums\DocumentStatus;
use App\Filament\Admin\Resources\Documents\Pages\EditDocument;
use App\Filament\Admin\Resources\Documents\Pages\ListDocuments;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\DocumentStatusService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentRegistryStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_approved_outside_and_no_approval_needed_leave_the_incomplete_list(): void
    {
        $admin = $this->admin();
        $outside = $this->document('Outside approval');
        $notNeeded = $this->document('No approval');
        $cancelled = $this->document('Cancelled paper');
        $stillOpen = $this->document('Still open');

        $this->actingAs($admin);

        DocumentStatusService::apply($outside, DocumentStatus::ApprovedOutside, now(), 'Jonas Petraitis', $admin);
        DocumentStatusService::apply($notNeeded, DocumentStatus::NotNeeded, now(), null, $admin);
        DocumentStatusService::apply($cancelled, DocumentStatus::Cancelled, now(), null, $admin);

        $outside->refresh();
        $notNeeded->refresh();
        $cancelled->refresh();

        $this->assertTrue($outside->isApproved());
        $this->assertTrue($outside->isLocked());
        $this->assertSame(DocumentStatus::ApprovedOutside, $outside->registryStatus());
        $this->assertSame('Jonas Petraitis', $outside->approvingPersonsLabel());
        $this->assertNotNull($outside->status_changed_at);

        $this->assertFalse($notNeeded->isApproved());
        $this->assertFalse($cancelled->isApproved());

        $incompleteIds = Document::query()->incomplete()->pluck('id')->all();
        $this->assertContains($stillOpen->getKey(), $incompleteIds);
        $this->assertNotContains($outside->getKey(), $incompleteIds);
        $this->assertNotContains($notNeeded->getKey(), $incompleteIds);
        $this->assertNotContains($cancelled->getKey(), $incompleteIds);
    }

    public function test_signed_statuses_do_not_lock_and_only_an_admin_can_reopen(): void
    {
        $admin = $this->admin();
        $manager = $this->userWithRole('manager');
        $document = $this->document('Paper contract');

        DocumentStatusService::apply($document, DocumentStatus::PaperSigned, now(), 'Board', $admin);
        $document->refresh();

        $this->assertFalse($document->isLocked());
        $this->assertSame(DocumentSignatureMark::Physical, $document->signatureMark());
        $this->assertTrue(Document::query()->incomplete()->whereKey($document->getKey())->exists());

        DocumentStatusService::apply($document, DocumentStatus::ApprovedOutside, now(), 'Board', $admin);
        $document->refresh();
        $this->assertTrue($document->isLocked());

        $this->expectException(\RuntimeException::class);
        DocumentStatusService::apply($document, DocumentStatus::New, now(), 'Board', $manager);
    }

    public function test_admin_can_reopen_a_locked_document(): void
    {
        $admin = $this->admin();
        $document = $this->document('Locked order');

        DocumentStatusService::apply($document, DocumentStatus::ApprovedOutside, now(), 'Admin User', $admin);
        DocumentStatusService::apply($document->fresh(), DocumentStatus::Cancelled, now(), 'Admin User', $admin);

        $document->refresh();
        $this->assertFalse($document->isLocked());
        $this->assertSame(DocumentStatus::Cancelled, $document->registryStatus());
        $this->assertFalse(Document::query()->incomplete()->whereKey($document->getKey())->exists());
    }

    public function test_documents_list_can_mark_status_inline_and_has_no_clone_action(): void
    {
        $admin = $this->admin();
        $document = $this->document('Inline status');

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->assertOk()
            ->assertSee('Status')
            ->assertSee('Status date')
            ->assertSee('Approving persons')
            ->assertDontSee('Clone')
            ->call('updateTableColumnState', 'status', (string) $document->getKey(), DocumentStatus::NotNeeded->value)
            ->assertHasNoErrors();

        $document->refresh();
        $this->assertSame(DocumentStatus::NotNeeded, $document->registryStatus());
        $this->assertFalse($document->isApproved());
        $this->assertNotNull($document->status_changed_at);
        $this->assertFalse(Document::query()->incomplete()->whereKey($document->getKey())->exists());
    }

    public function test_edit_form_can_mark_approved_outside_the_system(): void
    {
        $admin = $this->admin();
        $approver = User::factory()->create(['name' => 'Rasa', 'surname' => 'Kazlauskienė']);
        $document = $this->document('Form status');

        Livewire::actingAs($admin)
            ->test(EditDocument::class, ['record' => $document->getKey()])
            ->fillForm([
                'status' => DocumentStatus::ApprovedOutside->value,
                'status_changed_at' => '2026-12-18 09:30:00',
                'approving_person_ids' => [$approver->getKey()],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $document->refresh();
        $this->assertSame(DocumentStatus::ApprovedOutside, $document->registryStatus());
        $this->assertTrue($document->isLocked());
        $this->assertSame([$approver->getKey()], $document->approvingPersonIds());
        $this->assertSame('Rasa Kazlauskienė', $document->approving_persons);
        $this->assertSame('2026-12-18 09:30', $document->status_changed_at?->format('Y-m-d H:i'));
    }

    public function test_documents_list_saves_approving_persons_from_user_ids(): void
    {
        $admin = $this->admin();
        $first = User::factory()->create(['name' => 'Deividas', 'surname' => 'Arman']);
        $second = User::factory()->create(['name' => 'Žaneta', 'surname' => 'Jocienė']);
        $document = $this->document('Approving persons');

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->assertSee('Approving persons')
            ->call('updateTableColumnState', 'approving_person_ids', (string) $document->getKey(), [
                $first->getKey(),
                $second->getKey(),
            ])
            ->assertHasNoErrors();

        $document->refresh();
        $this->assertSame([$first->getKey(), $second->getKey()], $document->approvingPersonIds());
        $this->assertSame('Deividas Arman, Žaneta Jocienė', $document->approving_persons);
    }

    public function test_approving_persons_cannot_be_changed_after_approval_or_signing(): void
    {
        $admin = $this->admin();
        $original = User::factory()->create(['name' => 'Deividas', 'surname' => 'Arman']);
        $other = User::factory()->create(['name' => 'Žaneta', 'surname' => 'Jocienė']);

        $approved = $this->document('Approved persons');
        $approved->syncApprovingPersons([$original->getKey()]);
        DocumentStatusService::apply($approved, DocumentStatus::ApprovedOutside, now(), null, $admin);

        $signed = $this->document('Signed persons');
        $signed->syncApprovingPersons([$original->getKey()]);
        DocumentStatusService::apply($signed, DocumentStatus::PaperSigned, now(), null, $admin);

        $approved->refresh();
        $signed->refresh();
        $this->assertTrue($approved->approvingPersonsAreLocked());
        $this->assertTrue($signed->approvingPersonsAreLocked());
        $this->assertFalse($signed->isLocked());

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->call('updateTableColumnState', 'approving_person_ids', (string) $approved->getKey(), [$other->getKey()])
            ->assertHasNoErrors()
            ->call('updateTableColumnState', 'approving_person_ids', (string) $signed->getKey(), [$other->getKey()])
            ->assertHasNoErrors();

        $approved->refresh();
        $signed->refresh();
        $this->assertSame([$original->getKey()], $approved->approvingPersonIds());
        $this->assertSame([$original->getKey()], $signed->approvingPersonIds());

        Livewire::actingAs($admin)
            ->test(EditDocument::class, ['record' => $signed->getKey()])
            ->fillForm([
                'approving_person_ids' => [$other->getKey()],
                'name' => 'Signed persons',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $signed->refresh();
        $this->assertSame([$original->getKey()], $signed->approvingPersonIds());
        $this->assertSame('Deividas Arman', $signed->approving_persons);
    }

    private function admin(): User
    {
        return $this->userWithRole('admin');
    }

    private function userWithRole(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $user;
    }

    private function document(string $name): Document
    {
        $type = DocumentType::query()->first()
            ?? DocumentType::query()->create(['name' => 'Contract']);

        return Document::query()->create([
            'document_date' => '2026-03-01',
            'uploaded_on' => '2026-03-02',
            'name' => $name,
            'document_type_id' => $type->getKey(),
            'status' => DocumentStatus::New->value,
            'status_changed_at' => now(),
        ]);
    }
}
