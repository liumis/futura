<?php

namespace Tests\Feature;

use App\Models\DocumentTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentTemplateEditPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_trip_order_template_edit_page_renders_preview(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['email' => 'admin-template-edit@example.com']);
        $admin->assignRole('admin');

        $template = DocumentTemplate::query()
            ->where('key', DocumentTemplate::KEY_BUSINESS_TRIP_ORDER)
            ->firstOrFail();

        $this->actingAs($admin)
            ->get('/document-templates/'.$template->getKey().'/edit')
            ->assertOk()
            ->assertSee('Business trip order')
            ->assertSee('{{employee}}', false);
    }
}
