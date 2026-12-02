<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\DocumentTypes\Pages\ListDocumentTypes;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentTypeListDoubleClickCellEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_document_types_list_supports_double_click_name_edit(): void
    {
        $this->actingAsAdmin();

        $type = DocumentType::query()->create([
            'name' => 'Darbo sutartis',
        ]);

        $html = Livewire::test(ListDocumentTypes::class)->html();
        $this->assertStringContainsString('data-ss-cell-field="name"', $html);
        $this->assertStringContainsString('data-ss-record-key="'.$type->getKey().'"', $html);

        Livewire::test(ListDocumentTypes::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'Darbo sutartis (LT)'], arguments: [
                'recordKey' => (string) $type->getKey(),
                'field' => 'name',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('Darbo sutartis (LT)', $type->fresh()?->name);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-document-types-cell@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
