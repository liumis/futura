<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Invoices;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoicePackingSlipDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoices_list_shows_packing_slip_original_name(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Customer UAB',
            'company_id' => '123456789',
            'company_address' => 'Vilnius',
        ]);

        Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-PACK-1',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 21,
            'sum_inc_vat' => 121,
            'packing_slip_documents' => [
                [
                    'name' => '1-2026-08-01-packing-slip-lapas.pdf',
                    'original_name' => 'pakavimo-lapas.pdf',
                    'path' => 'invoices/2026/2026-08/1-2026-08-01-packing-slip-lapas.pdf',
                    'item_id' => 'item-pack-1',
                    'web_url' => 'https://sharepoint.example/packing.pdf',
                    'uploaded_at' => now()->toIso8601String(),
                ],
            ],
        ]);

        Livewire::test(Invoices::class)
            ->set('filters.month', 'any')
            ->assertOk()
            ->assertSee('Packing')
            ->assertSee('pakavimo-lapas.pdf')
            ->assertSee('https://sharepoint.example/packing.pdf')
            ->assertSee('Add more')
            ->assertDontSee('1-2026-08-01-packing-slip-lapas.pdf');
    }

    public function test_invoices_list_can_filter_by_packing_slip_presence(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Customer UAB',
            'company_id' => '123456789',
            'company_address' => 'Vilnius',
        ]);

        Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'FTE0991',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 21,
            'sum_inc_vat' => 121,
            'packing_slip_documents' => [
                [
                    'name' => '1-2026-08-01-packing-slip-a.pdf',
                    'original_name' => 'slip-a.pdf',
                    'path' => 'invoices/2026/2026-08/1-2026-08-01-packing-slip-a.pdf',
                    'web_url' => 'https://sharepoint.example/a.pdf',
                ],
            ],
        ]);

        Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'FTE0992',
            'invoice_date' => '2026-08-02',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 50,
            'vat' => 0,
            'sum_inc_vat' => 50,
        ]);

        Livewire::test(Invoices::class)
            ->set('filters.month', 'any')
            ->set('filters.packing_slip', 'with')
            ->assertOk()
            ->assertSee('FTE0991')
            ->assertDontSee('FTE0992');

        Livewire::test(Invoices::class)
            ->set('filters.month', 'any')
            ->set('filters.packing_slip', 'without')
            ->assertOk()
            ->assertSee('FTE0992')
            ->assertDontSee('FTE0991');

        Livewire::test(Invoices::class)
            ->set('filters.month', 'any')
            ->set('filters.packing_slip', 'missing')
            ->assertOk()
            ->assertSee('FTE0992')
            ->assertDontSee('FTE0991')
            ->assertSee('Missing');
    }

    public function test_invoices_list_opens_packing_slip_upload_action(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Customer UAB',
            'company_id' => '123456789',
            'company_address' => 'Vilnius',
        ]);
        $invoice = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-EMPTY-PACK',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 21,
            'sum_inc_vat' => 121,
        ]);

        Livewire::test(Invoices::class)
            ->set('filters.month', 'any')
            ->assertOk()
            ->assertSeeHtml("mountAction('uploadPackingSlipDocuments'")
            ->call('mountAction', 'uploadPackingSlipDocuments', ['invoiceId' => $invoice->getKey()])
            ->assertSet('mountedActions.0.name', 'uploadPackingSlipDocuments')
            ->assertSet('mountedActions.0.arguments.invoiceId', $invoice->getKey());
    }

    public function test_invoices_list_can_filter_and_update_packing_slip_code(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Customer UAB',
            'company_id' => '123456789',
            'company_address' => 'Vilnius',
        ]);

        $withCode = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'FTE0881',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 0,
            'sum_inc_vat' => 100,
            'packing_slip_code' => 'CMR-7788',
        ]);

        Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'FTE0882',
            'invoice_date' => '2026-08-02',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 50,
            'vat' => 0,
            'sum_inc_vat' => 50,
        ]);

        Livewire::test(Invoices::class)
            ->set('filters.month', 'any')
            ->set('filters.packing_slip_code', 'CMR-7788')
            ->assertOk()
            ->assertSee('FTE0881')
            ->assertSee('CMR-7788')
            ->assertDontSee('FTE0882')
            ->call('updatePackingSlipCode', $withCode->getKey(), 'WAYBILL-9')
            ->assertOk();

        $this->assertSame('WAYBILL-9', $withCode->fresh()->packing_slip_code);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-invoice-packing@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
