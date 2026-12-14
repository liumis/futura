<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Invoices;
use App\Models\Contact;
use App\Models\IncomeType;
use App\Models\Invoice;
use App\Models\InvoiceCode;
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

        $code = InvoiceCode::query()->create(['code' => '2410', 'name' => 'Pirkėjų skolos']);
        $invoice->financeLines()->create([
            'name' => 'Buyer receivable',
            'invoice_code_id' => $code->getKey(),
            'debit' => 121,
            'credit' => 0,
            'sort_order' => 1,
        ]);

        Livewire::test(Invoices::class)
            ->set('filters.month', 'any')
            ->assertOk()
            ->mountAction('invoiceQuickView', ['invoiceId' => $invoice->getKey()])
            ->assertActionMounted('invoiceQuickView');

        Livewire::test(Invoices::class)
            ->set('filters.month', 'any')
            ->callAction([
                ['name' => 'invoiceQuickView', 'arguments' => ['invoiceId' => $invoice->getKey()]],
                ['name' => 'editFromQuickView'],
            ])
            ->assertActionMounted('invoiceDetails');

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
        $this->assertStringContainsString('Ledger', $html);
        $this->assertStringContainsString('2410', $html);
        $this->assertStringContainsString('Buyer receivable', $html);
        $this->assertStringContainsString('Open in Invoices', $html);
        $this->assertStringContainsString('edit_invoice='.$invoice->getKey(), $html);
        $this->assertStringNotContainsString('/invoices/'.$invoice->getKey().'/file', $html);
        $this->assertStringNotContainsString('>LT</a>', $html);
        $this->assertStringNotContainsString('>EN</a>', $html);
        $this->assertStringNotContainsString('lang=lt', $html);
        $this->assertStringNotContainsString('lang=en', $html);
        $this->assertStringContainsString('Open in Invoices', $html);
    }
}
