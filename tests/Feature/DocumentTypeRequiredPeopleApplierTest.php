<?php

namespace Tests\Feature;

use App\Enums\DocumentTypeRequiredSigner;
use App\Enums\EmployeeStatus;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Employee;
use App\Models\User;
use App\Services\DocumentTypeRequiredPeopleApplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentTypeRequiredPeopleApplierTest extends TestCase
{
    use RefreshDatabase;

    public function test_approval_workflow_assigns_marked_manager_and_accountant(): void
    {
        Storage::fake('public');
        Role::findOrCreate('manager', 'web');
        Role::findOrCreate('accountant', 'web');

        $actor = User::factory()->create(['email' => 'uploader@example.com']);
        $managerUser = User::factory()->create(['email' => 'gm@example.com']);
        $accountant = User::factory()->create(['email' => 'acc@example.com']);
        $accountant->assignRole('accountant');

        Employee::query()->create([
            'name' => 'General',
            'surname' => 'Manager',
            'user_id' => $managerUser->getKey(),
            'status' => EmployeeStatus::Active,
            'is_general_manager' => true,
        ]);

        $type = DocumentType::query()->create([
            'name' => 'Pirkimo sąskaita test',
            'signature_required' => false,
            'approval_required' => true,
            'required_signers' => [
                DocumentTypeRequiredSigner::Manager->value,
                DocumentTypeRequiredSigner::Accountant->value,
            ],
        ]);

        $path = 'documents/test-approval.pdf';
        Storage::disk('public')->put($path, '%PDF-1.4 approval test');

        $document = Document::query()->create([
            'document_date' => now(),
            'name' => 'Needs confirm',
            'document_type_id' => $type->getKey(),
            'file_path' => $path,
            'user_uploaded_id' => $actor->getKey(),
            'flag_approved' => false,
        ]);

        $this->assertTrue(DocumentTypeRequiredPeopleApplier::applyIfNeeded($document->fresh(['documentType', 'uploadedBy']), $actor));

        $approverIds = $document->fresh()->approvers()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
        $this->assertEqualsCanonicalizing(
            [(int) $accountant->getKey(), (int) $managerUser->getKey()],
            $approverIds,
        );
        $this->assertFalse($document->fresh()->isApproved());
    }

    public function test_signature_workflow_falls_back_to_approvers_for_non_pdf(): void
    {
        Storage::fake('public');
        Role::findOrCreate('manager', 'web');

        $actor = User::factory()->create(['email' => 'author@example.com']);
        $managerUser = User::factory()->create(['email' => 'manager-role@example.com']);
        $managerUser->assignRole('manager');

        $type = DocumentType::query()->create([
            'name' => 'Signed type non-pdf',
            'signature_required' => true,
            'approval_required' => false,
            'required_signers' => [
                DocumentTypeRequiredSigner::Employee->value,
                DocumentTypeRequiredSigner::Manager->value,
            ],
        ]);

        $path = 'documents/memo.docx';
        Storage::disk('public')->put($path, 'not a pdf');

        $document = Document::query()->create([
            'document_date' => now(),
            'name' => 'Needs signers as confirm',
            'document_type_id' => $type->getKey(),
            'file_path' => $path,
            'user_uploaded_id' => $actor->getKey(),
            'flag_approved' => false,
        ]);

        $this->assertTrue(DocumentTypeRequiredPeopleApplier::applyIfNeeded($document->fresh(['documentType', 'uploadedBy']), $actor));

        $approverIds = $document->fresh()->approvers()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
        $this->assertEqualsCanonicalizing(
            [(int) $actor->getKey(), (int) $managerUser->getKey()],
            $approverIds,
        );
        $this->assertNull($document->fresh()->documentSigning);
    }

    public function test_skips_when_already_approved_or_suppressed(): void
    {
        Storage::fake('public');
        Role::findOrCreate('manager', 'web');

        $actor = User::factory()->create();
        $managerUser = User::factory()->create();
        $managerUser->assignRole('manager');

        $type = DocumentType::query()->create([
            'name' => 'Approved type',
            'approval_required' => true,
            'required_signers' => [DocumentTypeRequiredSigner::Manager->value],
        ]);

        $path = 'documents/done.pdf';
        Storage::disk('public')->put($path, '%PDF-1.4 done');

        $approved = Document::query()->create([
            'document_date' => now(),
            'name' => 'Already approved',
            'document_type_id' => $type->getKey(),
            'file_path' => $path,
            'user_uploaded_id' => $actor->getKey(),
            'flag_approved' => true,
            'user_approved_id' => $actor->getKey(),
            'approval_date' => now(),
        ]);

        $this->assertFalse(DocumentTypeRequiredPeopleApplier::applyIfNeeded($approved->fresh(['documentType', 'uploadedBy']), $actor));
        $this->assertSame(0, $approved->approvers()->count());

        $pending = Document::query()->create([
            'document_date' => now(),
            'name' => 'Suppressed',
            'document_type_id' => $type->getKey(),
            'file_path' => $path,
            'user_uploaded_id' => $actor->getKey(),
            'flag_approved' => false,
        ]);

        $applied = DocumentTypeRequiredPeopleApplier::withoutApplying(
            fn (): bool => DocumentTypeRequiredPeopleApplier::applyIfNeeded(
                $pending->fresh(['documentType', 'uploadedBy']),
                $actor,
            ),
        );

        $this->assertFalse($applied);
        $this->assertSame(0, $pending->approvers()->count());
    }

    public function test_skips_when_workflow_has_no_people_or_no_file(): void
    {
        Storage::fake('public');

        $actor = User::factory()->create();
        $type = DocumentType::query()->create([
            'name' => 'Empty people',
            'approval_required' => true,
            'required_signers' => null,
        ]);

        $withFile = Document::query()->create([
            'document_date' => now(),
            'name' => 'No people',
            'document_type_id' => $type->getKey(),
            'file_path' => 'documents/missing.pdf',
            'user_uploaded_id' => $actor->getKey(),
            'flag_approved' => false,
        ]);
        Storage::disk('public')->put('documents/missing.pdf', '%PDF-1.4');

        $this->assertFalse(DocumentTypeRequiredPeopleApplier::applyIfNeeded($withFile->fresh(['documentType', 'uploadedBy']), $actor));

        $typeWithPeople = DocumentType::query()->create([
            'name' => 'Has people no file',
            'approval_required' => true,
            'required_signers' => [DocumentTypeRequiredSigner::Manager->value],
        ]);

        $noFile = Document::query()->create([
            'document_date' => now(),
            'name' => 'No file yet',
            'document_type_id' => $typeWithPeople->getKey(),
            'file_path' => null,
            'user_uploaded_id' => $actor->getKey(),
            'flag_approved' => false,
        ]);

        $this->assertFalse(DocumentTypeRequiredPeopleApplier::applyIfNeeded($noFile->fresh(['documentType', 'uploadedBy']), $actor));
    }
}
