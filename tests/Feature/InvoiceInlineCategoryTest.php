<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\Invoices;
use App\Models\Contact;
use App\Models\ExpenseType;
use App\Models\IncomeType;
use App\Models\Invoice;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InvoiceInlineCategoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_invoices_list_can_change_category_inline(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Category Co',
            'company_id' => '111',
            'company_address' => 'Vilnius',
        ]);
        $income = IncomeType::query()->create(['name' => 'Prekės']);
        $expense = ExpenseType::query()->create(['name' => 'Nuoma']);

        $invoice = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-CAT-1',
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
            ->assertSee('INV-CAT-1')
            ->assertSeeHtml('wire:change="updateFinanceCategory('.$invoice->getKey())
            ->assertSee('Missing category')
            ->assertSee('Prekės')
            ->assertSee('Nuoma')
            ->assertSee(Invoice::OWN_ACCOUNT_LABEL)
            ->call('updateFinanceCategory', $invoice->getKey(), 'income:'.$income->getKey())
            ->assertSeeHtml('invoice-category-select--income');

        $invoice->refresh();
        $this->assertSame($income->getKey(), $invoice->income_type_id);
        $this->assertNull($invoice->expense_type_id);
        $this->assertFalse((bool) $invoice->is_own_account);
        $this->assertSame('income:'.$income->getKey(), $invoice->storedFinanceTypeValue());

        Livewire::test(Invoices::class)
            ->call('updateFinanceCategory', $invoice->getKey(), 'expense:'.$expense->getKey());

        $invoice->refresh();
        $this->assertNull($invoice->income_type_id);
        $this->assertSame($expense->getKey(), $invoice->expense_type_id);
        $this->assertFalse((bool) $invoice->is_own_account);

        Livewire::test(Invoices::class)
            ->call('updateFinanceCategory', $invoice->getKey(), Invoice::OWN_ACCOUNT_FILTER);

        $invoice->refresh();
        $this->assertTrue((bool) $invoice->is_own_account);
        $this->assertNull($invoice->income_type_id);
        $this->assertNull($invoice->expense_type_id);
        $this->assertSame(Invoice::OWN_ACCOUNT_FILTER, $invoice->storedFinanceTypeValue());

        Livewire::test(Invoices::class)
            ->call('updateFinanceCategory', $invoice->getKey(), '');

        $invoice->refresh();
        $this->assertFalse((bool) $invoice->is_own_account);
        $this->assertNull($invoice->income_type_id);
        $this->assertNull($invoice->expense_type_id);
        $this->assertNull($invoice->storedFinanceTypeValue());
    }

    public function test_inline_category_ignores_unknown_values(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Category Co',
            'company_id' => '222',
            'company_address' => 'Vilnius',
        ]);
        $income = IncomeType::query()->create(['name' => 'Paslaugos']);

        $invoice = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-CAT-2',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 50,
            'vat' => 0,
            'sum_inc_vat' => 50,
            'income_type_id' => $income->getKey(),
        ]);

        Livewire::test(Invoices::class)
            ->call('updateFinanceCategory', $invoice->getKey(), 'income:99999');

        $invoice->refresh();
        $this->assertSame($income->getKey(), $invoice->income_type_id);
    }

    public function test_invoice_number_can_be_updated_inline(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Number Co',
            'company_id' => '333',
            'company_address' => 'Vilnius',
        ]);

        $invoice = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-OLD',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 10,
            'vat' => 0,
            'sum_inc_vat' => 10,
        ]);

        Livewire::test(Invoices::class)
            ->call('updateInvoiceNumber', $invoice->getKey(), 'INV-NEW')
            ->assertOk();

        $this->assertSame('INV-NEW', $invoice->fresh()->invoice_number);
    }

    public function test_inline_invoice_number_rejects_duplicates(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Number Co',
            'company_id' => '444',
            'company_address' => 'Vilnius',
        ]);

        Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-TAKEN',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 10,
            'vat' => 0,
            'sum_inc_vat' => 10,
        ]);

        $invoice = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-OTHER',
            'invoice_date' => '2026-08-02',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 20,
            'vat' => 0,
            'sum_inc_vat' => 20,
        ]);

        Livewire::test(Invoices::class)
            ->call('updateInvoiceNumber', $invoice->getKey(), 'INV-TAKEN')
            ->assertNotified('Invoice number already exists');

        $this->assertSame('INV-OTHER', $invoice->fresh()->invoice_number);
    }

    public function test_inline_counterpart_and_date_updates(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Old Supplier UAB',
            'company_id' => '555',
            'company_address' => 'Vilnius',
        ]);

        $invoice = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-DATE',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 10,
            'vat' => 0,
            'sum_inc_vat' => 10,
        ]);

        Livewire::test(Invoices::class)
            ->call('updateInvoiceCounterpart', $invoice->getKey(), 'New Supplier UAB')
            ->assertOk();
        $this->assertSame('New Supplier UAB', $contact->fresh()?->company_name);

        Livewire::test(Invoices::class)
            ->call('updateInvoiceDate', $invoice->getKey(), '2026-11-09')
            ->assertOk();
        $this->assertSame('2026-11-09', optional($invoice->fresh()?->invoice_date)?->format('Y-m-d'));
    }

    public function test_inline_counterpart_creates_contact_when_missing(): void
    {
        $admin = $this->actingAsAdmin();

        $invoice = Invoice::query()->create([
            'contact_id' => null,
            'invoice_number' => 'INV-NO-CONTACT',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 10,
            'vat' => 0,
            'sum_inc_vat' => 10,
        ]);

        Livewire::test(Invoices::class)
            ->call('updateInvoiceCounterpart', $invoice->getKey(), 'New Buyer UAB')
            ->assertOk();

        $invoice->refresh()->load('contact');
        $this->assertNotNull($invoice->contact_id);
        $this->assertSame('New Buyer UAB', $invoice->contact?->company_name);
        $this->assertSame('New Buyer UAB', $invoice->counterpartLabel());
    }

    public function test_inline_counterpart_rejects_own_company_on_sales_invoice(): void
    {
        $admin = $this->actingAsAdmin();
        IncomeType::query()->create(['name' => 'Prekės']);
        $incomeId = IncomeType::query()->where('name', 'Prekės')->value('id');

        $invoice = Invoice::query()->create([
            'contact_id' => null,
            'invoice_number' => 'FTE0999',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 10,
            'vat' => 0,
            'sum_inc_vat' => 10,
            'income_type_id' => $incomeId,
        ]);

        Livewire::test(Invoices::class)
            ->call('updateInvoiceCounterpart', $invoice->getKey(), 'Futura textiles europe, UAB')
            ->assertNotified('Use the customer company, not Futura');

        $this->assertNull($invoice->fresh()->contact_id);
        $this->assertSame('—', $invoice->fresh()->counterpartLabel());
    }

    public function test_inline_counterpart_on_sales_does_not_rename_own_company_contact(): void
    {
        $admin = $this->actingAsAdmin();
        $own = Contact::query()->create([
            'company_name' => 'Futura Textiles Europe, UAB',
            'company_id' => '306740042',
            'company_address' => 'Vilnius',
        ]);
        $income = IncomeType::query()->create(['name' => 'Prekės']);

        $invoice = Invoice::query()->create([
            'contact_id' => $own->getKey(),
            'invoice_number' => 'FTE0888',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 10,
            'vat' => 0,
            'sum_inc_vat' => 10,
            'income_type_id' => $income->getKey(),
        ]);

        $this->assertSame('—', $invoice->counterpartLabel());

        Livewire::test(Invoices::class)
            ->call('updateInvoiceCounterpart', $invoice->getKey(), 'Vinilas, UAB')
            ->assertOk();

        $invoice->refresh()->load('contact');
        $this->assertSame('Futura Textiles Europe, UAB', $own->fresh()?->company_name);
        $this->assertNotSame($own->getKey(), $invoice->contact_id);
        $this->assertSame('Vinilas, UAB', $invoice->counterpartLabel());
    }

    public function test_inline_sum_updates_recalculate_vat_and_warn_unusual_lt_rate(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Vilnius Supplier UAB',
            'company_id' => '777',
            'company_address' => 'Vilnius',
            'company_country' => 'Lithuania',
        ]);

        $invoice = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-SUM',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 21,
            'sum_inc_vat' => 121,
        ]);

        $this->assertFalse($invoice->hasUnusualLithuaniaVatRate());

        Livewire::test(Invoices::class)
            ->call('updateInvoiceSum', $invoice->getKey(), 'sum_inc_vat', '109')
            ->assertOk();

        $invoice->refresh();
        $this->assertSame(100.0, (float) $invoice->sum_without_vat);
        $this->assertSame(109.0, (float) $invoice->sum_inc_vat);
        $this->assertSame(9.0, (float) $invoice->vat);
        $this->assertTrue($invoice->hasUnusualLithuaniaVatRate());

        Livewire::test(Invoices::class)
            ->call('updateInvoiceSum', $invoice->getKey(), 'sum_without_vat', '100')
            ->assertOk();

        Livewire::test(Invoices::class)
            ->call('updateInvoiceSum', $invoice->getKey(), 'sum_inc_vat', '121')
            ->assertOk();

        $this->assertFalse($invoice->fresh()->hasUnusualLithuaniaVatRate());
    }

    public function test_inline_vat_rate_keeps_net_and_recalculates_amounts(): void
    {
        $admin = $this->actingAsAdmin();

        $pvm1 = \App\Models\VatRate::query()->create([
            'classificator' => 'PVM1',
            'rate' => 21,
            'description' => 'Standard',
        ]);
        $pvm13 = \App\Models\VatRate::query()->create([
            'classificator' => 'PVM13',
            'rate' => 0,
            'description' => 'Intra-EU',
        ]);

        $invoice = Invoice::query()->create([
            'contact_id' => null,
            'invoice_number' => 'INV-VAT-RATE',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 21,
            'sum_inc_vat' => 121,
            'vat_rate_id' => $pvm1->getKey(),
            'income_type_id' => \App\Models\IncomeType::query()->create(['name' => 'Sales'])->getKey(),
        ]);

        Livewire::test(Invoices::class)
            ->call('updateInvoiceVatRate', $invoice->getKey(), $pvm13->getKey())
            ->assertOk()
            ->assertNotified('PVM classificator updated');

        $invoice->refresh();
        $this->assertSame((int) $pvm13->getKey(), (int) $invoice->vat_rate_id);
        $this->assertSame(100.0, (float) $invoice->sum_without_vat);
        $this->assertSame(0.0, (float) $invoice->vat);
        $this->assertSame(100.0, (float) $invoice->sum_inc_vat);
    }

    public function test_inline_vat_amount_keeps_net_and_updates_total(): void
    {
        $admin = $this->actingAsAdmin();

        $invoice = Invoice::query()->create([
            'contact_id' => null,
            'invoice_number' => 'INV-VAT-AMOUNT',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 21,
            'deductible_vat' => 21,
            'sum_inc_vat' => 121,
            'income_type_id' => \App\Models\IncomeType::query()->create(['name' => 'Sales'])->getKey(),
        ]);

        Livewire::test(Invoices::class)
            ->call('updateInvoiceSum', $invoice->getKey(), 'vat', '10.50')
            ->assertOk();

        $invoice->refresh();
        $this->assertSame(100.0, (float) $invoice->sum_without_vat);
        $this->assertSame(10.5, (float) $invoice->vat);
        $this->assertSame(10.5, (float) $invoice->deductible_vat);
        $this->assertSame(110.5, (float) $invoice->sum_inc_vat);
    }

    public function test_inline_currency_update_syncs_euro_amount(): void
    {
        $admin = $this->actingAsAdmin();

        $invoice = Invoice::query()->create([
            'contact_id' => null,
            'invoice_number' => 'INV-CURRENCY',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 0,
            'sum_inc_vat' => 100,
            'currency' => 'EUR',
            'income_type_id' => \App\Models\IncomeType::query()->create(['name' => 'Sales'])->getKey(),
        ]);

        Livewire::test(Invoices::class)
            ->call('updateInvoiceCurrency', $invoice->getKey(), 'USD')
            ->assertOk()
            ->assertNotified('Currency updated');

        $this->assertSame('USD', $invoice->fresh()->currencyCode());
    }

    public function test_inline_invoice_line_field_updates_product_labels(): void
    {
        $admin = $this->actingAsAdmin();

        $collection = \App\Models\Collection::factory()->create(['name' => 'Agnona']);
        $color = \App\Models\Color::factory()->create([
            'collection_id' => $collection->getKey(),
            'color_name' => 'Arctic',
            'color_code' => 'AR',
        ]);
        $product = \App\Models\Product::factory()->create([
            'color_id' => $color->getKey(),
            'product_code' => 'AG-AR-20',
            'alternative_code' => null,
            'name' => '20',
        ]);
        $order = \App\Models\Order::factory()->create();
        \App\Models\OrderItem::query()->create([
            'order_id' => $order->getKey(),
            'product_id' => $product->getKey(),
            'amount' => 1,
        ]);

        $invoice = Invoice::query()->create([
            'contact_id' => null,
            'order_id' => $order->getKey(),
            'invoice_number' => 'FTE0999',
            'invoice_date' => '2026-08-01',
            'upload_date' => '2026-08-24',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 0,
            'sum_inc_vat' => 100,
            'income_type_id' => \App\Models\IncomeType::query()->create(['name' => 'Sales'])->getKey(),
        ]);

        Livewire::test(Invoices::class)
            ->call('updateInvoiceLineField', $invoice->getKey(), $product->getKey(), 'collection', 'Borga')
            ->assertOk();

        Livewire::test(Invoices::class)
            ->call('updateInvoiceLineField', $invoice->getKey(), $product->getKey(), 'color', 'Black')
            ->assertOk();

        Livewire::test(Invoices::class)
            ->call('updateInvoiceLineField', $invoice->getKey(), $product->getKey(), 'product_code', 'BO-BK-20')
            ->assertOk();

        $this->assertSame('Borga', $collection->fresh()->name);
        $this->assertSame('Black', $color->fresh()->color_name);
        $this->assertSame('BO-BK-20', $product->fresh()->product_code);
    }

    public function test_inline_category_propagates_to_sibling_invoices(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Inline Prop Co',
            'company_id' => 'INL-PROP',
            'company_address' => 'Vilnius',
        ]);
        $expense = ExpenseType::query()->create(['name' => 'Transportas']);

        $a = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-INL-A',
            'invoice_date' => '2026-11-01',
            'upload_date' => '2026-11-01',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 10,
            'vat' => 0,
            'sum_inc_vat' => 10,
        ]);
        $b = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-INL-B',
            'invoice_date' => '2026-11-02',
            'upload_date' => '2026-11-02',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 20,
            'vat' => 0,
            'sum_inc_vat' => 20,
        ]);

        Livewire::test(Invoices::class)
            ->call('updateFinanceCategory', $a->getKey(), 'expense:'.$expense->getKey())
            ->assertOk();

        $this->assertSame((int) $expense->getKey(), (int) $a->fresh()?->expense_type_id);
        $this->assertSame((int) $expense->getKey(), (int) $b->fresh()?->expense_type_id);
        $this->assertSame('expense:'.$expense->getKey(), $contact->fresh()?->default_finance_type);
        $this->assertGreaterThan(0, $a->fresh()?->financeLines()->count());
        $this->assertGreaterThan(0, $b->fresh()?->financeLines()->count());
    }

    public function test_fill_missing_from_suppliers_action_fills_siblings(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Fill Action Co',
            'company_id' => 'FILL-1',
            'company_address' => 'Vilnius',
        ]);
        $expense = ExpenseType::query()->create(['name' => 'Paslaugos']);

        Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-FILL-OK',
            'invoice_date' => '2026-11-01',
            'upload_date' => '2026-11-01',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 10,
            'vat' => 0,
            'sum_inc_vat' => 10,
            'expense_type_id' => $expense->getKey(),
        ]);
        $missing = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-FILL-MISS',
            'invoice_date' => '2026-11-02',
            'upload_date' => '2026-11-02',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 30,
            'vat' => 0,
            'sum_inc_vat' => 30,
        ]);

        Livewire::test(Invoices::class)
            ->assertActionExists('fillMissingCategoriesFromSuppliers')
            ->assertActionExists('prefillLedger')
            ->callAction('fillMissingCategoriesFromSuppliers')
            ->assertOk()
            ->assertNotified();

        $this->assertSame((int) $expense->getKey(), (int) $missing->fresh()?->expense_type_id);
    }

    public function test_missing_category_filter_lists_uncategorized_invoices_across_months(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Gap Co',
            'company_id' => '555',
            'company_address' => 'Vilnius',
        ]);
        $income = IncomeType::query()->create(['name' => 'Prekės']);

        $missing = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-MISS-1',
            'invoice_date' => '2026-05-15',
            'upload_date' => '2026-05-16',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 40,
            'vat' => 0,
            'sum_inc_vat' => 40,
        ]);

        Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-OK-1',
            'invoice_date' => '2026-05-16',
            'upload_date' => '2026-05-16',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 50,
            'vat' => 0,
            'sum_inc_vat' => 50,
            'income_type_id' => $income->getKey(),
        ]);

        Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'GL-OB-TEST',
            'invoice_date' => '2026-03-31',
            'upload_date' => '2026-03-31',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 0,
            'vat' => 0,
            'sum_inc_vat' => 0,
            'is_own_account' => true,
            'gl_generated_type' => 'opening',
            'gl_generated_key' => 'opening:2026-03-31',
        ]);

        Livewire::test(Invoices::class)
            ->set('filters.month', '2026-12')
            ->set('filters.finance_kind', 'missing')
            ->assertSet('filters.month', 'any')
            ->assertSee('Missing category')
            ->assertSee('INV-MISS-1')
            ->assertDontSee('INV-OK-1')
            ->assertDontSee('GL-OB-TEST');

        $this->assertNull($missing->fresh()->income_type_id);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-invoice-category@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
