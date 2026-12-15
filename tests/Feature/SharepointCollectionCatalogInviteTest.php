<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Collections\Pages\EditCollection;
use App\Filament\Customer\Pages\CollectionDocuments;
use App\Models\Collection;
use App\Models\SharepointSetting;
use App\Models\User;
use App\Services\SharepointCollectionCatalog;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SharepointCollectionCatalogInviteTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_customer_is_invited_once_to_the_collections_catalog(): void
    {
        $this->readySharepoint();
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create(['email' => 'buyer@example.com']);
        $customer->assignRole(User::ROLE_CUSTOMER);

        $this->assertTrue(SharepointCollectionCatalog::invite($customer));
        $this->assertNotNull($customer->fresh()->collection_catalog_invited_at);
        $this->assertFalse(SharepointCollectionCatalog::invite($customer->fresh()));

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), '/drives/drive-1/items/folder-1/invite')
                && $request['recipients'][0]['email'] === 'buyer@example.com'
                && $request['sendInvitation'] === true
                && $request['roles'] === ['read'];
        });

        $this->assertSame(
            1,
            collect(Http::recorded())->filter(
                fn (array $pair): bool => str_contains($pair[0]->url(), '/invite'),
            )->count(),
        );
    }

    public function test_a_forced_invite_can_be_sent_again_and_a_collection_invite_names_the_folder(): void
    {
        $this->readySharepoint();
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $customer = User::factory()->create(['email' => 'buyer@example.com']);
        $customer->assignRole(User::ROLE_CUSTOMER);
        $customer->forceFill(['collection_catalog_invited_at' => now()])->save();

        $collection = Collection::factory()->create(['name' => 'Agnona']);

        $this->assertTrue(SharepointCollectionCatalog::invite($customer->fresh(), force: true));
        $this->assertTrue(SharepointCollectionCatalog::inviteToCollection($customer->fresh(), $collection));

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), '/invite')
                && str_contains((string) $request->body(), 'Agnona');
        });
    }

    public function test_request_access_notifies_admins_without_calling_sharepoint(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $customer = User::factory()->create([
            'email' => 'buyer@example.com',
            'company_name' => 'Buyer Co',
        ]);
        $customer->assignRole(User::ROLE_CUSTOMER);
        Filament::setCurrentPanel(Filament::getPanel('customer'));

        Http::fake();

        $this->assertSame(1, SharepointCollectionCatalog::requestAccess($customer));
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame('SharePoint access requested', $admin->notifications()->first()?->data['title'] ?? null);
        Http::assertNothingSent();
    }

    public function test_customer_page_offers_request_access_and_collection_edit_can_invite(): void
    {
        $this->readySharepoint();
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $customer = User::factory()->create(['email' => 'buyer@example.com', 'company_name' => 'Buyer Co']);
        $customer->assignRole(User::ROLE_CUSTOMER);
        $collection = Collection::factory()->create(['name' => 'Agnona']);

        Filament::setCurrentPanel(Filament::getPanel('customer'));
        Livewire::actingAs($customer)
            ->test(CollectionDocuments::class)
            ->assertActionVisible('requestAccess')
            ->callAction('requestAccess');

        $this->assertSame(1, $admin->fresh()->notifications()->count());

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($admin)
            ->test(EditCollection::class, ['record' => $collection->getKey()])
            ->assertActionVisible('inviteCustomer')
            ->callAction('inviteCustomer', data: [
                'user_id' => $customer->getKey(),
            ]);

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/invite')
            && str_contains((string) $request->body(), 'buyer@example.com'));
    }

    public function test_catalog_folder_sits_under_the_sharepoint_root(): void
    {
        $this->readySharepoint();

        $this->assertSame('SS Documents/collections', SharepointCollectionCatalog::folderPath());
    }

    private function readySharepoint(): void
    {
        SharepointSetting::instance()->update([
            'is_enabled' => true,
            'tenant_id' => 'tenant',
            'client_id' => 'client',
            'client_secret' => 'secret',
            'site_id' => 'site-1',
            'drive_id' => 'drive-1',
            'site_url' => 'https://contoso.sharepoint.com/sites/docs',
            'root_folder_path' => 'SS Documents',
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'login.microsoftonline.com')) {
                return Http::response([
                    'access_token' => 'token',
                    'expires_in' => 3600,
                ]);
            }

            if (str_contains($request->url(), '/invite')) {
                return Http::response(['value' => []], 200);
            }

            return Http::response([
                'id' => 'folder-1',
                'webUrl' => 'https://contoso.sharepoint.com/sites/docs/collections',
            ], 200);
        });
    }
}
