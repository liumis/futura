<?php

namespace Tests\Feature;

use App\Enums\DocumentTypeRequiredSigner;
use App\Filament\Admin\Resources\DocumentTypes\Pages\EditDocumentType;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentTypeSignatureApprovalFlagsTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_seeds_known_types_with_usable_defaults(): void
    {
        $pvm = DocumentType::query()->create(['name' => 'PVM deklaracija']);
        $leave = DocumentType::query()->create(['name' => 'Atostogų prašymas']);
        $invoice = DocumentType::query()->create(['name' => 'Pardavimo sąskaita']);

        $this->applyMigrationNameDefaults();

        $pvm->refresh();
        $leave->refresh();
        $invoice->refresh();

        $this->assertTrue($pvm->signature_required);
        $this->assertTrue($pvm->approval_required);
        $this->assertSame(
            [
                DocumentTypeRequiredSigner::Accountant->value,
                DocumentTypeRequiredSigner::Manager->value,
            ],
            $pvm->required_signers,
        );

        $this->assertTrue($leave->signature_required);
        $this->assertTrue($leave->approval_required);
        $this->assertSame(
            [
                DocumentTypeRequiredSigner::Employee->value,
                DocumentTypeRequiredSigner::Manager->value,
            ],
            $leave->required_signers,
        );

        $this->assertFalse($invoice->signature_required);
        $this->assertFalse($invoice->approval_required);
        $this->assertNull($invoice->required_signers);
    }

    public function test_edit_form_saves_signature_approval_and_required_signers(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $type = DocumentType::query()->create([
            'name' => 'Custom type',
            'signature_required' => false,
            'approval_required' => false,
            'required_signers' => null,
        ]);

        Livewire::actingAs($admin)
            ->test(EditDocumentType::class, ['record' => $type->getKey()])
            ->assertOk()
            ->assertSee('Signature required')
            ->assertSee('Approval required')
            ->fillForm([
                'signature_required' => true,
            ])
            ->assertSee('Whose signature is required')
            ->fillForm([
                'approval_required' => true,
                'required_signers' => [
                    DocumentTypeRequiredSigner::Employee->value,
                    DocumentTypeRequiredSigner::Manager->value,
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $type->refresh();
        $this->assertTrue($type->signature_required);
        $this->assertTrue($type->approval_required);
        $this->assertSame(
            [
                DocumentTypeRequiredSigner::Employee->value,
                DocumentTypeRequiredSigner::Manager->value,
            ],
            $type->required_signers,
        );
        $this->assertSame(
            ['Document author (employee)', 'Manager'],
            $type->requiredSignerLabels(),
        );
    }

    public function test_turning_off_signature_clears_required_signers(): void
    {
        $type = DocumentType::query()->create([
            'name' => 'Temp',
            'signature_required' => true,
            'required_signers' => [
                DocumentTypeRequiredSigner::Accountant->value,
            ],
        ]);

        $type->update(['signature_required' => false]);

        $this->assertFalse($type->fresh()->signature_required);
        $this->assertNull($type->fresh()->required_signers);
    }

    private function applyMigrationNameDefaults(): void
    {
        $migration = require database_path('migrations/2026_12_16_141500_add_signature_and_approval_flags_to_document_types.php');
        $method = new \ReflectionMethod($migration, 'defaultsForName');
        $method->setAccessible(true);

        foreach (DocumentType::query()->get() as $type) {
            [$signatureRequired, $approvalRequired, $signers] = $method->invoke($migration, $type->name);
            $type->forceFill([
                'signature_required' => $signatureRequired,
                'approval_required' => $approvalRequired,
                'required_signers' => $signers === [] ? null : $signers,
            ])->save();
        }
    }
}
