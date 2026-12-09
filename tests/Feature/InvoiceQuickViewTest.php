<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Invoices;
use App\Models\Contact;
use App\Models\IncomeType;
use App\Models\Invoice;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceQuickViewTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoices_page_can_open_quick_view_modal(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-invoice-qv@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $contact = Contact::query()->create([
            'company_name' => 'Quick View Buyer UAB',
            'company_id' => '999001',
            'company_address' => 'Vilnius',
            'company_country' => 'Lithuania',
        ]);
        $income = IncomeType::query()->create(['name' => 'Paslaugos']);

        $invoice = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'FTE0777',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-01',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 21,
            'sum_inc_vat' => 121,
            'income_type_id' => $income->getKey(),
            'sales_lines' => [
                [
                    'description' => 'Consulting hours',
                    'quantity' => 2,
                    'unit_price' => 50,
                    'line_total' => 100,
                ],
            ],
        ]);

        Livewire::test(Invoices::class)
            ->set('filters.month', 'any')
            ->assertOk()
            ->mountAction('invoiceQuickView', ['invoiceId' => $invoice->getKey()])
            ->assertActionMounted('invoiceQuickView');

        $html = view('filament.admin.components.invoice-quick-view', [
            'invoice' => $invoice->fresh([
                'contact',
                'vatRate',
                'incomeType',
                'expenseType',
                'order.user',
                'order.orderItems.product.color.collection',
                'order.package',
            ]),
        ])->render();

        $this->assertStringContainsString('FTE0777', $html);
        $this->assertStringContainsString('Quick View Buyer UAB', $html);
        $this->assertStringContainsString('Consulting hours', $html);
        $this->assertStringContainsString('Open in Invoices', $html);
        $this->assertStringContainsString('edit_invoice='.$invoice->getKey(), $html);
        $this->assertStringContainsString('Open file', $html);
        $this->assertStringContainsString('/invoices/'.$invoice->getKey().'/file', $html);

        $invoice->forceFill([
            'sharepoint_web_url' => 'https://example.sharepoint.com/sites/docs/FTE0777.pdf',
        ])->save();

        $htmlWithFile = view('filament.admin.components.invoice-quick-view', [
            'invoice' => $invoice->fresh([
                'contact',
                'vatRate',
                'incomeType',
                'expenseType',
                'order.user',
                'order.orderItems.product.color.collection',
                'order.package',
            ]),
        ])->render();

        $this->assertStringContainsString('Open file', $htmlWithFile);
        $this->assertStringContainsString('https://example.sharepoint.com/sites/docs/FTE0777.pdf', $htmlWithFile);
        $this->assertStringContainsString('Open in Invoices', $htmlWithFile);
    }
}
