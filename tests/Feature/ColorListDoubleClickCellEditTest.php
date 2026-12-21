<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Colors\Pages\ListColors;
use App\Models\Color;
use App\Models\Collection;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ColorListDoubleClickCellEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_colors_list_supports_double_click_edits(): void
    {
        $this->actingAsAdmin();

        $collection = Collection::factory()->create(['name' => 'Agnona']);
        $other = Collection::factory()->create(['name' => 'Paloma']);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '101',
            'color_name' => 'White',
            'recommended_stock' => 200,
            'default_order' => 10,
        ]);

        $html = Livewire::test(ListColors::class)->html();
        $this->assertStringContainsString('data-ss-cell-field="collection"', $html);
        $this->assertStringContainsString('data-ss-cell-field="color_name"', $html);
        $this->assertStringContainsString('data-ss-cell-field="color_code"', $html);
        $this->assertStringContainsString('data-ss-cell-field="recommended_stock"', $html);
        $this->assertStringContainsString('data-ss-cell-field="default_order"', $html);
        $this->assertStringContainsString('Auto checked order', $html);
        $this->assertStringContainsString('data-ss-record-key="'.$color->id.'"', $html);
        $this->assertTrue((bool) $color->fresh()?->auto_checked_order);

        Livewire::test(ListColors::class)
            ->callAction('doubleClickCellEdit', data: ['value' => $other->id], arguments: [
                'recordKey' => (string) $color->id,
                'field' => 'collection',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame($other->id, (int) $color->fresh()?->collection_id);

        Livewire::test(ListColors::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 'Blanc'], arguments: [
                'recordKey' => (string) $color->id,
                'field' => 'color_name',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('Blanc', $color->fresh()?->color_name);

        Livewire::test(ListColors::class)
            ->callAction('doubleClickCellEdit', data: ['value' => '103'], arguments: [
                'recordKey' => (string) $color->id,
                'field' => 'color_code',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame('103', $color->fresh()?->color_code);

        Livewire::test(ListColors::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 1250], arguments: [
                'recordKey' => (string) $color->id,
                'field' => 'recommended_stock',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame(1250, (int) $color->fresh()?->recommended_stock);

        Livewire::test(ListColors::class)
            ->callAction('doubleClickCellEdit', data: ['value' => 24], arguments: [
                'recordKey' => (string) $color->id,
                'field' => 'default_order',
            ])
            ->assertHasNoActionErrors();
        $this->assertSame(24, (int) $color->fresh()?->default_order);

        Livewire::test(ListColors::class)
            ->call('updateTableColumnState', 'auto_checked_order', (string) $color->id, false)
            ->assertHasNoErrors();
        $this->assertFalse((bool) $color->fresh()?->auto_checked_order);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-colors-cell@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
