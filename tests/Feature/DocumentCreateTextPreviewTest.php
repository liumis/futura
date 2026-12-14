<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Documents\Pages\CreateDocument;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentCreateTextPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_page_previews_free_text_before_save(): void
    {
        Storage::fake('public');
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-doc-preview@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(CreateDocument::class)
            ->assertSee('Type the document here')
            ->fillForm([
                'name' => 'Internal note',
                'document_body' => '<p>Need a stamp and two signatures.</p>',
            ])
            ->assertSee('Open in a new tab')
            ->assertSee('preview-');

        $files = Storage::disk('public')->allFiles('documents/tmp');
        $this->assertNotEmpty($files);
        $this->assertStringStartsWith('%PDF', (string) Storage::disk('public')->get($files[0]));
    }
}
