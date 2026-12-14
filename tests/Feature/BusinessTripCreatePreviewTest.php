<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\BusinessTripRequests\Pages\CreateBusinessTripRequest;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BusinessTripCreatePreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_page_includes_a_document_preview_before_save(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-trip-preview@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(CreateBusinessTripRequest::class)
            ->assertOk()
            ->assertSee('Files selected above can be previewed before you save');
    }
}
