<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Collections\Pages\ListCollections;
use App\Models\Collection;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CollectionListDoubleClickCellEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_collection_cells_are_marked_for_double_click_edit(): void
    {
        $this->actingAsAdmin();

        $collection = Collection::factory()->create([
            'name' => 'Agnona',
            'price' => 6.90,
            'cost' => 4.99,
        ]);

        $html = Livewire::test(ListCollections::class)->html();

        $this->assertStringContainsString('data-ss-cell-edit="1"', $html);
        $this->assertStringContainsString('data-ss-cell-field="supplier"', $html);
        $this->assertStringContainsString('data-ss-cell-field="warehouse"', $html);
        $this->assertStringContainsString('data-ss-cell-field="name"', $html);
        $this->assertStringContainsString('data-ss-cell-field="price"', $html);
        $this->assertStringContainsString('data-ss-cell-field="cost"', $html);
        $this->assertStringContainsString('data-ss-cell-field="country_of_origin"', $html);
        $this->assertStringContainsString('data-ss-cell-field="warehouse_note"', $html);
        $this->assertStringContainsString('Auto checked order', $html);
        $this->assertTrue((bool) $collection->fresh()?->auto_checked_order);
        $this->assertStringContainsString('data-ss-record-key="'.$collection->id.'"', $html);
        $this->assertStringNotContainsString('fi-ta-text-input', $html);
    }

    public function test_double_click_edit_updates_price_and_name(): void
    {
        $this->actingAsAdmin();

        $collection = Collection::factory()->create([
            'name' => 'Old Name',
            'price' => 1.00,
            'cost' => 0.50,
        ]);

        Livewire::test(ListCollections::class)
            ->callAction('doubleClickCellEdit', data: [
                'value' => '12.34',
            ], arguments: [
                'recordKey' => (string) $collection->id,
                'field' => 'price',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(12.34, (float) $collection->fresh()?->price);

        Livewire::test(ListCollections::class)
            ->callAction('doubleClickCellEdit', data: [
                'value' => 'New Name',
            ], arguments: [
                'recordKey' => (string) $collection->id,
                'field' => 'name',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('New Name', $collection->fresh()?->name);

        Livewire::test(ListCollections::class)
            ->callAction('doubleClickCellEdit', data: [
                'value' => 'Keep rolls upright',
            ], arguments: [
                'recordKey' => (string) $collection->id,
                'field' => 'warehouse_note',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('Keep rolls upright', $collection->fresh()?->warehouse_note);

        Livewire::test(ListCollections::class)
            ->call('updateTableColumnState', 'auto_checked_order', (string) $collection->id, false)
            ->assertHasNoErrors();
        $this->assertFalse((bool) $collection->fresh()?->auto_checked_order);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate(User::ROLE_ADMIN, 'web');
        $user = User::factory()->create(['email' => 'admin-collections-dbl@example.com']);
        $user->assignRole(User::ROLE_ADMIN);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($user);

        return $user;
    }
}
