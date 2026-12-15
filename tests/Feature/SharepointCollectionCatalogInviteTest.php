<?php

namespace Tests\Feature;

use App\Filament\Admin\Resources\Collections\Pages\EditCollection;
use App\Filament\Admin\Resources\Customers\Pages\EditCustomer;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Filament\Customer\Pages\CollectionDocuments;
use App\Models\Collection;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SharepointCollectionCatalogInviteTest extends TestCase
{
    use RefreshDatabase;

    public function test_customers_are_not_offered_a_sharepoint_invitation(): void
    {
        Role::findOrCreate(User::ROLE_ADMIN, 'web');
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        $admin = User::factory()->create();
        $admin->assignRole(User::ROLE_ADMIN);
        $customer = User::factory()->create(['email' => 'buyer@example.com', 'company_name' => 'Buyer Co']);
        $customer->assignRole(User::ROLE_CUSTOMER);
        $collection = Collection::factory()->create(['name' => 'Agnona']);

        Filament::setCurrentPanel(Filament::getPanel('customer'));
        Livewire::actingAs($customer)
            ->test(CollectionDocuments::class)
            ->assertActionDoesNotExist('requestAccess');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::actingAs($admin)
            ->test(EditCollection::class, ['record' => $collection->getKey()])
            ->assertActionDoesNotExist('inviteCustomer');

        Livewire::actingAs($admin)
            ->test(EditCustomer::class, ['record' => $customer->getKey()])
            ->assertActionDoesNotExist('inviteToSharepoint');

        Livewire::actingAs($admin)
            ->test(ListCustomers::class)
            ->assertTableActionDoesNotExist('inviteToSharepoint');
    }

    public function test_a_customer_is_not_sent_to_sharepoint_when_a_document_file_cannot_be_read(): void
    {
        Role::findOrCreate(User::ROLE_ADMIN, 'web');
        Role::findOrCreate(User::ROLE_CUSTOMER, 'web');

        $customer = User::factory()->create();
        $customer->assignRole(User::ROLE_CUSTOMER);
        $admin = User::factory()->create();
        $admin->assignRole(User::ROLE_ADMIN);

        $type = DocumentType::query()->firstOrCreate(['name' => 'Other']);
        $document = Document::query()->create([
            'document_date' => '2026-11-14',
            'name' => 'Spec',
            'document_type_id' => $type->getKey(),
            'flag_approved' => false,
            'sharepoint_item_id' => 'item-1',
            'sharepoint_web_url' => 'https://contoso.sharepoint.com/spec.pdf',
            'sharepoint_files' => [[
                'name' => 'spec.pdf',
                'path' => 'docs/spec.pdf',
                'item_id' => 'item-1',
                'web_url' => 'https://contoso.sharepoint.com/spec.pdf',
            ]],
        ]);
        $document->customers()->attach($customer->getKey());

        $this->actingAs($customer)
            ->get(route('documents.file', $document))
            ->assertNotFound();

        $this->actingAs($admin)
            ->get(route('documents.file', $document))
            ->assertRedirect('https://contoso.sharepoint.com/spec.pdf');
    }
}
