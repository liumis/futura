<?php

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Filament\Admin\Resources\Documents\Pages\ListDocuments;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentListFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_author_type_and_date_range_filter_the_list_and_customers_column_is_gone(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['name' => 'Admin', 'surname' => 'User']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $author = User::factory()->create(['name' => 'Deividas', 'surname' => 'Arman']);
        $other = User::factory()->create(['name' => 'Kristina', 'surname' => 'Arman']);
        $contract = DocumentType::query()->create(['name' => 'Contract']);
        $order = DocumentType::query()->create(['name' => 'Order']);

        $deividasContract = Document::query()->create([
            'document_date' => '2026-03-10',
            'uploaded_on' => '2026-03-10',
            'name' => 'Deividas contract',
            'document_type_id' => $contract->getKey(),
            'user_uploaded_id' => $author->getKey(),
        ]);
        $kristinaOrder = Document::query()->create([
            'document_date' => '2026-06-01',
            'uploaded_on' => '2026-06-01',
            'name' => 'Kristina order',
            'document_type_id' => $order->getKey(),
            'user_uploaded_id' => $other->getKey(),
        ]);

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->assertSee('Author')
            ->assertSee('Type')
            ->assertSee('From')
            ->assertSee('Until')
            ->assertSee('Contract (1)')
            ->assertSee('Order (1)')
            ->assertDontSee('customers_count')
            ->assertCanSeeTableRecords([$deividasContract, $kristinaOrder])
            ->set('authorId', (string) $author->getKey())
            ->assertCanSeeTableRecords([$deividasContract])
            ->assertCanNotSeeTableRecords([$kristinaOrder])
            ->set('authorId', '')
            ->set('documentTypeId', (string) $order->getKey())
            ->assertCanSeeTableRecords([$kristinaOrder])
            ->assertCanNotSeeTableRecords([$deividasContract])
            ->set('documentTypeId', '')
            ->set('dateFrom', '2026-03-01')
            ->set('dateUntil', '2026-03-31')
            ->assertCanSeeTableRecords([$deividasContract])
            ->assertCanNotSeeTableRecords([$kristinaOrder]);
    }

    public function test_status_and_file_filters_limit_the_documents_list(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['name' => 'Admin', 'surname' => 'User']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $type = DocumentType::query()->create([
            'name' => 'Contract',
            'signature_required' => true,
        ]);

        $withFile = Document::query()->create([
            'document_date' => '2026-03-10',
            'uploaded_on' => '2026-03-10',
            'name' => 'Signed contract',
            'document_type_id' => $type->getKey(),
            'status' => DocumentStatus::Signed->value,
            'file_path' => 'documents/signed-contract.pdf',
        ]);
        $withoutFile = Document::query()->create([
            'document_date' => '2026-06-01',
            'uploaded_on' => '2026-06-01',
            'name' => 'Open contract',
            'document_type_id' => $type->getKey(),
            'status' => DocumentStatus::New->value,
        ]);

        Livewire::actingAs($admin)
            ->test(ListDocuments::class)
            ->assertSee('Status')
            ->assertSee('File')
            ->assertCanSeeTableRecords([$withFile, $withoutFile])
            ->set('status', DocumentStatus::Signed->value)
            ->assertCanSeeTableRecords([$withFile])
            ->assertCanNotSeeTableRecords([$withoutFile])
            ->set('status', '')
            ->set('file', 'yes')
            ->assertCanSeeTableRecords([$withFile])
            ->assertCanNotSeeTableRecords([$withoutFile])
            ->set('file', 'no')
            ->assertCanSeeTableRecords([$withoutFile])
            ->assertCanNotSeeTableRecords([$withFile]);
    }
}
