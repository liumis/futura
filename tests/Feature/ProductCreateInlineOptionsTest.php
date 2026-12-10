<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Products\Pages\CreateProduct;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductCreateInlineOptionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_product_page_loads_with_type_and_color_fields(): void
    {
        $this->actingAsAdmin();

        ProductType::query()->firstOrCreate(
            ['key' => ProductType::KEY_ARTIFICIAL_LEATHER],
            ['name' => 'Artificial leather', 'requires_color' => true],
        );

        Livewire::test(CreateProduct::class)
            ->assertSuccessful()
            ->assertFormFieldExists('product_type_id')
            ->assertFormFieldExists('color_id');
    }

    public function test_can_create_product_with_newly_created_type_and_color(): void
    {
        $this->actingAsAdmin();

        $type = ProductType::query()->create([
            'name' => 'Custom goods',
            'key' => 'custom_goods',
            'requires_color' => true,
        ]);

        $collection = Collection::factory()->create(['name' => 'Inline Coll']);
        $color = Color::factory()->create([
            'collection_id' => $collection->id,
            'color_code' => '901',
            'color_name' => 'Inline Blue',
        ]);

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'product_type_id' => $type->id,
                'color_id' => $color->id,
                'name' => '30',
                'product_code' => 'INLINE-901-30',
                'cost' => 1.5,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('products', [
            'product_type_id' => $type->id,
            'color_id' => $color->id,
            'product_code' => 'INLINE-901-30',
            'name' => '30',
        ]);

        $this->assertSame(1, Product::query()->where('product_code', 'INLINE-901-30')->count());
    }

    public function test_color_field_hidden_when_product_type_does_not_require_color(): void
    {
        $this->actingAsAdmin();

        $catalog = ProductType::query()->firstOrCreate(
            ['key' => ProductType::KEY_CATALOG],
            ['name' => 'Catalog', 'requires_color' => false],
        );
        $catalog->forceFill(['requires_color' => false])->save();

        Livewire::test(CreateProduct::class)
            ->fillForm([
                'product_type_id' => $catalog->id,
            ])
            ->assertFormFieldIsHidden('color_id');
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');

        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        return $admin;
    }
}
