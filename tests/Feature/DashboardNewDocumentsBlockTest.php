<?php

namespace Tests\Feature;

use App\Enums\AdminModule;
use App\Filament\Admin\Pages\Dashboard;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use App\Services\DashboardLayout;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardNewDocumentsBlockTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_lists_newest_documents(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['email' => 'dash-new-docs@example.com']);
        $admin->assignRole('admin');
        $admin->forceFill([
            'modules' => [AdminModule::Documents->value, AdminModule::Reports->value],
        ])->save();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $type = DocumentType::query()->create(['name' => 'Sutartis']);
        $older = Document::query()->create([
            'name' => 'Old file',
            'document_type_id' => $type->getKey(),
            'document_date' => '2026-01-01',
            'uploaded_on' => '2026-01-01',
            'user_uploaded_id' => $admin->getKey(),
            'flag_approved' => true,
        ]);
        $older->forceFill(['created_at' => now()->subDays(3)])->save();

        $newer = Document::query()->create([
            'name' => 'Fresh upload',
            'document_type_id' => $type->getKey(),
            'document_date' => '2026-12-17',
            'uploaded_on' => '2026-12-17',
            'user_uploaded_id' => $admin->getKey(),
            'flag_approved' => false,
        ]);
        $newer->forceFill(['created_at' => now()])->save();

        $page = Livewire::test(Dashboard::class)
            ->assertOk()
            ->assertSee('New documents')
            ->assertSee('Fresh upload')
            ->assertSee('Sutartis');

        $rows = $page->instance()->getNewDocuments();
        $this->assertSame('Fresh upload', $rows->first()['document']->name);
        $this->assertTrue($rows->contains(
            fn (array $row): bool => $row['document']->is($older),
        ));
        $this->assertContains(
            DashboardLayout::BLOCK_NEW_DOCUMENTS,
            DashboardLayout::blockIds(),
        );
    }
}
