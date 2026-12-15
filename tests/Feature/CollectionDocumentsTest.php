<?php

namespace Tests\Feature;

use App\Filament\Customer\Pages\CollectionDocuments;
use App\Models\Collection;
use App\Models\User;
use App\Services\SharepointCollectionUploader;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CollectionDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_start_with_every_collection_until_some_are_unchecked(): void
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);

        $agnona = Collection::factory()->create(['name' => 'Agnona']);
        $paloma = Collection::factory()->create(['name' => 'Paloma']);

        $customer->refresh();

        $this->assertFalse($customer->restrict_collections);
        $this->assertTrue($customer->canSeeCollection($agnona));
        $this->assertTrue($customer->canSeeCollection($paloma));
        $this->assertEqualsCanonicalizing(
            [$agnona->getKey(), $paloma->getKey()],
            Collection::query()->visibleTo($customer)->pluck('id')->all(),
        );

        $customer->syncVisibleCollections([(int) $agnona->getKey()]);

        $this->assertTrue($customer->fresh()->restrict_collections);
        $this->assertTrue($customer->canSeeCollection($agnona));
        $this->assertFalse($customer->canSeeCollection($paloma));
        $this->assertSame([(int) $agnona->getKey()], Collection::query()->visibleTo($customer)->pluck('id')->all());

        $customer->syncVisibleCollections([(int) $agnona->getKey(), (int) $paloma->getKey()]);

        $this->assertFalse($customer->fresh()->restrict_collections);
        $this->assertSame([], $customer->visibleCollections()->pluck('collections.id')->all());
    }

    public function test_product_documents_page_lists_only_visible_collection_files(): void
    {
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);
        Filament::setCurrentPanel(Filament::getPanel('customer'));
        $this->actingAs($customer);

        $agnona = Collection::factory()->create([
            'name' => 'Agnona',
            'sharepoint_files' => [[
                'name' => 'agnona-spec.pdf',
                'path' => 'collections/1-Agnona/agnona-spec.pdf',
                'item_id' => 'item-agnona',
                'web_url' => 'https://contoso.sharepoint.com/agnona-spec.pdf',
            ]],
        ]);
        Collection::factory()->create([
            'name' => 'Paloma',
            'sharepoint_files' => [[
                'name' => 'paloma-spec.pdf',
                'path' => 'collections/2-Paloma/paloma-spec.pdf',
                'item_id' => 'item-paloma',
                'web_url' => 'https://contoso.sharepoint.com/paloma-spec.pdf',
            ]],
        ]);

        $customer->syncVisibleCollections([(int) $agnona->getKey()]);

        $this->assertTrue(CollectionDocuments::shouldRegisterNavigation());

        Livewire::test(CollectionDocuments::class)
            ->assertSee('Agnona')
            ->assertSee('agnona-spec.pdf')
            ->assertDontSee('Paloma')
            ->assertDontSee('paloma-spec.pdf');

        $this->actingAs($customer)
            ->get(route('collection-documents.file', ['collection' => $agnona, 'index' => 0]))
            ->assertNotFound();

        $paloma = Collection::query()->where('name', 'Paloma')->firstOrFail();
        $this->actingAs($customer)
            ->get(route('collection-documents.file', ['collection' => $paloma, 'index' => 0]))
            ->assertForbidden();
    }

    public function test_sharepoint_folder_uses_the_collection_id_and_name(): void
    {
        $collection = Collection::factory()->create(['name' => 'Agnona / Paloma']);

        $folder = SharepointCollectionUploader::folderPathForCollection($collection);

        $this->assertSame('collections/'.$collection->getKey().'-Agnona - Paloma', $folder);
    }
}
