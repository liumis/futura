<?php

namespace Tests\Feature;

use App\Enums\DocumentSignatureMark;
use App\Filament\Admin\Resources\Documents\Pages\CreateDocument;
use App\Filament\Admin\Resources\Documents\Pages\EditDocument;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentSignatureAndUploadDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_date_defaults_to_today_when_missing(): void
    {
        $admin = $this->userWithRole('admin');
        $document = $this->document();
        $document->forceFill(['uploaded_on' => null])->save();

        Livewire::actingAs($admin)
            ->test(CreateDocument::class)
            ->assertFormSet([
                'uploaded_on' => now()->toDateString(),
            ]);

        Livewire::actingAs($admin)
            ->test(EditDocument::class, ['record' => $document->getKey()])
            ->assertFormSet([
                'uploaded_on' => now()->toDateString(),
            ])
            ->fillForm([
                'name' => 'Supply contract',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $document->refresh();
        $this->assertSame(now()->toDateString(), $document->uploaded_on?->toDateString());
    }

    public function test_admin_can_set_signature_and_a_different_upload_date(): void
    {
        $admin = $this->userWithRole('admin');
        $document = $this->document();

        Livewire::actingAs($admin)
            ->test(EditDocument::class, ['record' => $document->getKey()])
            ->fillForm([
                'document_date' => '2026-01-10',
                'uploaded_on' => '2026-02-03',
                'signature_mark' => DocumentSignatureMark::Electronic->value,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $document->refresh();
        $this->assertSame('2026-01-10', $document->document_date?->toDateString());
        $this->assertSame('2026-02-03', $document->uploaded_on?->toDateString());
        $this->assertSame(DocumentSignatureMark::Electronic, $document->signatureMark());
        $this->assertTrue(Document::query()->signed()->whereKey($document->getKey())->exists());
    }

    public function test_a_manager_cannot_change_document_or_upload_dates(): void
    {
        $manager = $this->userWithRole('manager');
        $document = $this->document();

        Livewire::actingAs($manager)
            ->test(EditDocument::class, ['record' => $document->getKey()])
            ->assertFormFieldIsDisabled('document_date')
            ->assertFormFieldIsDisabled('uploaded_on')
            ->fillForm([
                'document_date' => '2020-01-01',
                'uploaded_on' => '2020-01-02',
                'signature_mark' => DocumentSignatureMark::Physical->value,
                'name' => 'Renamed by manager',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $document->refresh();
        $this->assertSame('2026-03-01', $document->document_date?->toDateString());
        $this->assertSame('2026-03-02', $document->uploaded_on?->toDateString());
        $this->assertSame('Renamed by manager', $document->name);
        $this->assertSame(DocumentSignatureMark::Physical, $document->signatureMark());
    }

    private function userWithRole(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $user;
    }

    private function document(): Document
    {
        $type = DocumentType::query()->create(['name' => 'Contract']);

        return Document::query()->create([
            'document_date' => '2026-03-01',
            'uploaded_on' => '2026-03-02',
            'name' => 'Supply contract',
            'document_type_id' => $type->getKey(),
        ]);
    }
}
