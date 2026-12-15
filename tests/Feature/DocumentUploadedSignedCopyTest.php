<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Documents\Pages\CreateDocument;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentUploadedSignedCopyTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin');

        $this->admin = User::factory()->create([
            'email' => 'admin-uploaded-signed-copy@example.com',
        ]);
        $this->admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);

        DocumentType::query()->firstOrCreate(['name' => 'Other']);
    }

    public function test_signature_field_replaces_the_mark_as_signed_toggle(): void
    {
        Livewire::test(CreateDocument::class)
            ->assertDontSee('Mark as signed')
            ->assertFormFieldIsVisible('signature_mark')
            ->assertFormFieldIsVisible('signer_user_ids');
    }
}
