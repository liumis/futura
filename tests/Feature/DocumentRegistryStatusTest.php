<?php

namespace Tests\Feature;

use App\Enums\DocumentSignatureMark;
use App\Enums\DocumentStatus;
use App\Filament\Admin\Resources\Documents\Pages\EditDocument;
use App\Filament\Admin\Resources\Documents\Pages\ListDocuments;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\SharepointSetting;
use App\Models\User;
use App\Services\DocumentStatusService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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
            ->assertHasNoFormErrors()
            ->assertActionMounted('selectApprovingPersons')
            ->setActionData([
                'approving_person_ids' => [$approver->getKey()],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $document->refresh();
        $this->assertSame(DocumentStatus::ApprovedOutside, $document->registryStatus());
        $this->assertTrue($document->isLocked());
        $this->assertSame([$approver->getKey()], $document->approvingPersonIds());
        $this->assertSame('Rasa Kazlauskienė', $document->approving_persons);
        $this->assertSame('2026-12-18 07:30', $document->status_changed_at?->timezone('UTC')->format('Y-m-d H:i'));
    }

    public function test_edit_form_opens_approving_persons_popup_after_paper_signed(): void
    {
        $admin = $this->admin();
        $person = User::factory()->create([
            'name' => 'Žaneta',
            'surname' => 'Jocienė',
            'is_active' => true,
        ]);
        $document = $this->document('Edit paper signed');

        Livewire::actingAs($admin)
            ->test(EditDocument::class, ['record' => $document->getKey()])
            ->fillForm([
                'status' => DocumentStatus::PaperSigned->value,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertActionMounted('selectApprovingPersons')
            ->setActionData([
                'approving_person_ids' => [$person->getKey()],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $document->refresh();
        $this->assertSame(DocumentStatus::PaperSigned, $document->registryStatus());
        $this->assertSame([$person->getKey()], $document->approvingPersonIds());
    }

    public function test_edit_form_shows_approving_person_names_instead_of_ids(): void
    {
        $admin = $this->admin();
        $active = User::factory()->create([
            'name' => 'Rasa',
            'surname' => 'Kazlauskienė',
            'is_active' => true,
        ]);
        $inactive = User::factory()->create([
            'name' => 'Jonas',
            'surname' => 'Petraitis',
            'is_active' => false,
        ]);

        $activeDocument = $this->document('Active approver');
        $activeDocument->forceFill([
            'approving_person_ids' => [$active->getKey()],
            'approving_persons' => 'stored-active-label',
        ])->save();

        $inactiveDocument = $this->document('Inactive approver');
        $inactiveDocument->forceFill([
            'approving_person_ids' => [$inactive->getKey()],
            'approving_persons' => 'stored-inactive-label',
        ])->save();

        $activeHtml = Livewire::actingAs($admin)
            ->test(EditDocument::class, ['record' => $activeDocument->getKey()])
            ->html();

        $inactiveHtml = Livewire::actingAs($admin)
            ->test(EditDocument::class, ['record' => $inactiveDocument->getKey()])
            ->html();

        $this->assertStringContainsString('Kazlausk', $activeHtml);
        $this->assertStringContainsString('Jonas Petraitis', $inactiveHtml);
        $this->assertMatchesRegularExpression('/initialOptionLabels: JSON\.parse\(\'\[\{[^]]*Jonas Petraitis/', $inactiveHtml);
    }

    public function test_changing_status_to_approved_opens_approving_persons_popup_and_sets_the_approve_mark(): void
    {
        $admin = $this->admin();
        $person = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'is_active' => true,
        ]);
        $document = $this->document('Approve popup');
        $this->fakeSharepoint();
        Storage::disk('public')->put('documents/approve-popup.pdf', '%PDF-1.4 approval test');
        $document->forceFill(['file_path' => 'documents/approve-popup.pdf'])->save();

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->call('updateTableColumnState', 'status', (string) $document->getKey(), DocumentStatus::Approved->value)
            ->assertHasNoErrors()
            ->assertActionMounted('selectApprovingPersons')
            ->setActionData([
                'approving_person_ids' => [$person->getKey()],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $document->refresh();
        $this->assertSame(DocumentStatus::Approved, $document->registryStatus());
        $this->assertTrue($document->isApproved());
        $this->assertTrue($document->flag_approved);
        $this->assertSame([$person->getKey()], $document->approvingPersonIds());
        $this->assertSame('Deividas Arman', $document->approving_persons);
    }

    public function test_changing_status_to_paper_signed_opens_approving_persons_popup(): void
    {
        $admin = $this->admin();
        $person = User::factory()->create([
            'name' => 'Žaneta',
            'surname' => 'Jocienė',
            'is_active' => true,
        ]);
        $document = $this->document('Paper signed popup');

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->call('updateTableColumnState', 'status', (string) $document->getKey(), DocumentStatus::PaperSigned->value)
            ->assertActionMounted('selectApprovingPersons')
            ->setActionData([
                'approving_person_ids' => [$person->getKey()],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $document->refresh();
        $this->assertSame(DocumentStatus::PaperSigned, $document->registryStatus());
        $this->assertFalse($document->isApproved());
        $this->assertSame([$person->getKey()], $document->approvingPersonIds());
    }

    public function test_changing_status_to_signed_opens_approving_persons_popup(): void
    {
        $admin = $this->admin();
        $person = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'is_active' => true,
        ]);
        $document = $this->document('Signed popup');

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->call('updateTableColumnState', 'status', (string) $document->getKey(), DocumentStatus::Signed->value)
            ->assertActionMounted('selectApprovingPersons')
            ->setActionData([
                'approving_person_ids' => [$person->getKey()],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $document->refresh();
        $this->assertSame(DocumentStatus::Signed, $document->registryStatus());
        $this->assertFalse($document->isApproved());
        $this->assertSame([$person->getKey()], $document->approvingPersonIds());
    }

    public function test_approved_status_completes_approval_when_approvers_are_assigned(): void
    {
        $admin = $this->admin();
        $approver = User::factory()->create(['is_active' => true]);
        $document = $this->document('Assigned approver');
        $this->fakeSharepoint();
        Storage::disk('public')->put('documents/assigned-approver.pdf', '%PDF-1.4 approval test');
        $document->forceFill(['file_path' => 'documents/assigned-approver.pdf'])->save();
        $document->approvers()->attach($approver->getKey(), ['approved_at' => null]);

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->call('updateTableColumnState', 'status', (string) $document->getKey(), DocumentStatus::Approved->value)
            ->assertHasNoErrors()
            ->assertActionMounted('selectApprovingPersons');

        $document->refresh();
        $this->assertSame(DocumentStatus::Approved, $document->registryStatus());
        $this->assertTrue($document->isApproved());
        $this->assertTrue($document->flag_approved);
    }

    public function test_approving_persons_popup_requires_a_person_and_does_not_reopen_after_signing(): void
    {
        $admin = $this->admin();
        $person = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'is_active' => true,
        ]);
        $other = User::factory()->create([
            'name' => 'Žaneta',
            'surname' => 'Jocienė',
            'is_active' => true,
        ]);
        $document = $this->document('Signed then paper');

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->call('updateTableColumnState', 'status', (string) $document->getKey(), DocumentStatus::Signed->value)
            ->assertActionMounted('selectApprovingPersons')
            ->setActionData([
                'approving_person_ids' => [],
            ])
            ->callMountedAction()
            ->assertHasActionErrors(['approving_person_ids'])
            ->setActionData([
                'approving_person_ids' => [$person->getKey()],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->call('updateTableColumnState', 'status', (string) $document->getKey(), DocumentStatus::PaperSigned->value)
            ->assertSet('mountedActions', []);

        $document->refresh();
        $this->assertSame(DocumentStatus::PaperSigned, $document->registryStatus());
        $this->assertSame([$person->getKey()], $document->approvingPersonIds());

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->call('updateTableColumnState', 'approving_person_ids', (string) $document->getKey(), [$other->getKey()])
            ->assertHasNoErrors();

        $document->refresh();
        $this->assertSame([$person->getKey()], $document->approvingPersonIds());
    }

    public function test_paper_signature_mark_sets_paper_signed_and_reopening_clears_the_mark(): void
    {
        $admin = $this->admin();
        $person = User::factory()->create([
            'name' => 'Rasa',
            'surname' => 'Kazlauskienė',
            'is_active' => true,
        ]);
        $document = $this->document('Signature mark');

        Livewire::actingAs($admin)
            ->test(EditDocument::class, ['record' => $document->getKey()])
            ->fillForm([
                'signature_mark' => DocumentSignatureMark::Physical->value,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertActionMounted('selectApprovingPersons')
            ->setActionData([
                'approving_person_ids' => [$person->getKey()],
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $document->refresh();
        $this->assertSame(DocumentStatus::PaperSigned, $document->registryStatus());
        $this->assertSame(DocumentSignatureMark::Physical, $document->signatureMark());
        $this->assertTrue($document->approvingPersonsAreLocked());

        $this->actingAs($admin);
        DocumentStatusService::apply($document, DocumentStatus::New, now(), null, $admin);

        $document->refresh();
        $this->assertSame(DocumentStatus::New, $document->registryStatus());
        $this->assertSame(DocumentSignatureMark::Unsigned, $document->signatureMark());
        $this->assertFalse($document->approvingPersonsAreLocked());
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
        $type = DocumentType::query()->where('signature_required', true)->first()
            ?? DocumentType::query()->create([
                'name' => 'Contract',
                'signature_required' => true,
            ]);

        return Document::query()->create([
            'document_date' => '2026-03-01',
            'uploaded_on' => '2026-03-02',
            'name' => $name,
            'document_type_id' => $type->getKey(),
            'status' => DocumentStatus::New->value,
            'status_changed_at' => now(),
        ]);
    }

    private function fakeSharepoint(): void
    {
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
                'id' => 'approved-item',
                'webUrl' => 'https://sharepoint.example/approve-popup.pdf',
                'name' => 'approve-popup.pdf',
            ], 200),
        ]);
    }
}
