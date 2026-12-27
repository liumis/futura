<?php

namespace Tests\Feature;

use App\Enums\ActivityLogEvent;
use App\Enums\PaymentSchedule;
use App\Filament\Admin\Pages\OpenInvoices;
use App\Models\ActivityLog;
use App\Models\CompanySetting;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Services\InvoicesChartReportBuilder;
use App\Services\OpenInvoicesReportBuilder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OpenInvoicesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-26');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_admin_can_open_open_invoices_page(): void
    {
        $this->actingAsAdmin();

        $this->get('/open-invoices')
            ->assertOk()
            ->assertSee('Open invoices')
            ->assertSee('Customers owe us')
            ->assertSee('We owe suppliers')
            ->assertSee('Contracts')
            ->assertSee('Chart')
            ->assertSee('Due in 10 days')
            ->assertSee('Still to collect')
            ->assertSee('No open invoices in this view.');
    }

    public function test_old_late_payments_and_chart_urls_redirect_to_open_invoices(): void
    {
        $this->actingAsAdmin();

        $this->get('/reports-late-payments')
            ->assertRedirect(OpenInvoices::getUrl([
                'bucket' => OpenInvoicesReportBuilder::BUCKET_LATE,
            ]));
        $this->get('/reports-invoices-chart')
            ->assertRedirect(OpenInvoices::getUrl([
                'side' => OpenInvoicesReportBuilder::SIDE_CHART,
            ]));
    }

    public function test_page_lists_open_sales_invoice_and_can_switch_side_and_bucket(): void
    {
        $admin = $this->actingAsAdmin();
        $customer = Contact::query()->create([
            'company_name' => 'REMVESTA',
            'company_id' => '222',
            'company_address' => 'Vilnius',
        ]);
        $supplier = Contact::query()->create([
            'company_name' => 'Yarn Ltd',
            'company_id' => '333',
            'company_address' => 'Kaunas',
        ]);

        Invoice::query()->create([
            'contact_id' => $customer->getKey(),
            'invoice_number' => 'FTE-200',
            'invoice_date' => '2026-10-01',
            'upload_date' => '2026-10-01',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 165.29,
            'vat' => 34.71,
            'sum_inc_vat' => 200,
            'payment_term' => 30,
            'paid_amount' => 0,
            'paid' => false,
        ]);
        Invoice::query()->create([
            'contact_id' => $supplier->getKey(),
            'invoice_number' => 'SUP-200',
            'invoice_date' => '2026-12-10',
            'upload_date' => '2026-12-10',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 33.06,
            'vat' => 6.94,
            'sum_inc_vat' => 40,
            'payment_term' => 30,
            'paid_amount' => 0,
            'paid' => false,
        ]);

        Livewire::test(OpenInvoices::class)
            ->assertOk()
            ->assertSee('REMVESTA')
            ->assertSee('FTE-200')
            ->assertSee('Late 56d')
            ->assertSee('€200.00')
            ->assertDontSee('SUP-200')
            ->call('setBucket', OpenInvoicesReportBuilder::BUCKET_CURRENT)
            ->assertSee('No open invoices in this view.')
            ->assertDontSee('FTE-200')
            ->call('setSide', OpenInvoicesReportBuilder::SIDE_PAYABLE)
            ->assertSee('Yarn Ltd')
            ->assertSee('SUP-200')
            ->assertSee('Left 14d')
            ->assertSee('Still to pay')
            ->assertSee('Generate SEPA')
            ->assertDontSee('FTE-200');
    }

    public function test_open_invoices_list_sorts_columns(): void
    {
        $admin = $this->actingAsAdmin();
        $alpha = Contact::query()->create([
            'company_name' => 'Alpha Buyer',
            'company_id' => '901',
            'company_address' => 'Vilnius',
        ]);
        $zeta = Contact::query()->create([
            'company_name' => 'Zeta Buyer',
            'company_id' => '902',
            'company_address' => 'Kaunas',
        ]);

        Invoice::query()->create([
            'contact_id' => $zeta->getKey(),
            'invoice_number' => 'FTE-ZETA',
            'invoice_date' => '2026-11-01',
            'upload_date' => '2026-11-01',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 80,
            'vat' => 0,
            'sum_inc_vat' => 80,
            'payment_term' => 10,
            'paid_amount' => 0,
            'paid' => false,
        ]);
        Invoice::query()->create([
            'contact_id' => $alpha->getKey(),
            'invoice_number' => 'FTE-ALPHA',
            'invoice_date' => '2026-12-01',
            'upload_date' => '2026-12-01',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 40,
            'vat' => 0,
            'sum_inc_vat' => 40,
            'payment_term' => 30,
            'paid_amount' => 0,
            'paid' => false,
        ]);

        Livewire::test(OpenInvoices::class)
            ->assertSee('FTE-ZETA')
            ->assertSee('FTE-ALPHA')
            ->assertSee('Late')
            ->assertSee('Left')
            ->call('sortListBy', 'company')
            ->assertSet('listSort', 'company')
            ->assertSet('listSortDirection', 'asc')
            ->assertSeeInOrder(['FTE-ALPHA', 'FTE-ZETA'])
            ->call('sortListBy', 'company')
            ->assertSet('listSortDirection', 'desc')
            ->assertSeeInOrder(['FTE-ZETA', 'FTE-ALPHA'])
            ->call('sortListBy', 'outstanding')
            ->assertSet('listSort', 'outstanding')
            ->assertSet('listSortDirection', 'desc')
            ->assertSeeInOrder(['FTE-ZETA', 'FTE-ALPHA']);
    }

    public function test_due_soon_and_late_buckets_and_contracts_tab(): void
    {
        $admin = $this->actingAsAdmin();
        $supplier = Contact::query()->create([
            'company_name' => 'Soon Supplier',
            'company_id' => '555',
            'company_address' => 'Vilnius',
        ]);

        Invoice::query()->create([
            'contact_id' => $supplier->getKey(),
            'invoice_number' => 'SOON-8',
            'invoice_date' => '2026-12-20',
            'upload_date' => '2026-12-20',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 80,
            'vat' => 0,
            'sum_inc_vat' => 80,
            'payment_term' => 12,
            'paid_amount' => 0,
            'paid' => false,
        ]);
        Payment::factory()->create([
            'name' => 'Warehouse rent',
            'contact_id' => $supplier->id,
            'amount' => 800,
            'schedule' => PaymentSchedule::OneTime,
            'due_date' => '2026-12-20',
            'paid' => false,
        ]);

        Livewire::test(OpenInvoices::class)
            ->call('setSide', OpenInvoicesReportBuilder::SIDE_PAYABLE)
            ->call('setBucket', OpenInvoicesReportBuilder::BUCKET_DUE_SOON)
            ->assertSee('SOON-8')
            ->assertSee('Left 6d')
            ->call('setBucket', OpenInvoicesReportBuilder::BUCKET_LATE)
            ->assertDontSee('SOON-8')
            ->call('setSide', OpenInvoicesReportBuilder::SIDE_CONTRACT)
            ->call('setBucket', OpenInvoicesReportBuilder::BUCKET_LATE)
            ->assertSee('Warehouse rent')
            ->assertSee('Generate SEPA');
    }

    public function test_generate_sepa_logs_selected_partial_amount(): void
    {
        $iban = 'LT121000011101001000';
        CompanySetting::query()->create([
            'company_name' => 'UAB Futura',
            'company_iban' => $iban,
            'company_bic' => 'AGBLLT2X',
        ]);

        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Supplier UAB',
            'company_id' => '666',
            'company_address' => 'Vilnius',
            'bank_account' => $iban,
            'bank_bic' => 'AGBLLT2X',
        ]);
        $invoice = Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'SUP-SEPA-1',
            'invoice_date' => '2026-12-01',
            'upload_date' => '2026-12-01',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 21,
            'sum_inc_vat' => 121,
            'payment_term' => 10,
            'paid_amount' => 21,
            'paid' => false,
        ]);

        $component = Livewire::test(OpenInvoices::class)
            ->call('setSide', OpenInvoicesReportBuilder::SIDE_PAYABLE)
            ->assertSee('SUP-SEPA-1')
            ->set('selectedRowKeys', ['invoice_'.$invoice->getKey()])
            ->assertSet('paymentAmounts.invoice_'.$invoice->getKey(), 100.0);

        $component
            ->callAction('makeBankPayment', data: [
                'payments' => [
                    [
                        'selection_key' => 'invoice_'.$invoice->getKey(),
                        'amount' => 40.5,
                    ],
                ],
            ])
            ->assertHasNoActionErrors()
            ->assertFileDownloaded();

        $log = ActivityLog::query()
            ->where('event_key', ActivityLogEvent::ReportDownloaded->value)
            ->where('description', 'like', '%SEPA open invoices%')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame($admin->getKey(), $log->user_id);
        $this->assertSame(40.5, (float) data_get($log->properties, 'rows.0.amount'));
        $this->assertSame('SUP-SEPA-1', data_get($log->properties, 'rows.0.number'));
        $this->assertFalse((bool) $invoice->fresh()?->paid);
    }

    public function test_chart_tab_shows_invoice_chart_filters(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Filter Co',
            'company_id' => '333',
            'company_address' => 'Kaunas',
            'company_country' => 'Lithuania',
        ]);
        Invoice::query()->create([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-LIVE',
            'invoice_date' => '2026-11-10',
            'upload_date' => '2026-11-10',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 45.45,
            'vat' => 9.55,
            'sum_inc_vat' => 55,
            'payment_term' => 30,
            'paid_amount' => 0,
            'paid' => false,
        ]);

        Livewire::test(OpenInvoices::class)
            ->call('setSide', OpenInvoicesReportBuilder::SIDE_CHART)
            ->set('data.month', 'any')
            ->set('data.from', null)
            ->set('data.until', null)
            ->assertSee('Group by')
            ->assertSee('Direction')
            ->assertSee('Payment due date')
            ->assertSee('Invoices by payment due date')
            ->assertSee('INV-LIVE')
            ->assertDontSee('Generate SEPA')
            ->set('data.date_basis', InvoicesChartReportBuilder::DATE_BASIS_INVOICE)
            ->assertSee('Invoices by payment status')
            ->assertSee('Paid')
            ->assertSee('Unpaid')
            ->assertSee('Late')
            ->call('setChartStatus', InvoicesChartReportBuilder::STATUS_UNPAID)
            ->assertSee('INV-LIVE')
            ->call('sortChartBy', 'company')
            ->assertSet('chartSort', 'company')
            ->assertSet('chartSortDirection', 'asc')
            ->set('data.direction', InvoicesChartReportBuilder::DIRECTION_EXPENSE)
            ->assertSee('INV-LIVE')
            ->set('data.direction', InvoicesChartReportBuilder::DIRECTION_INCOME)
            ->assertDontSee('INV-LIVE');
    }

    public function test_chart_tab_filters_late_and_sorts_columns(): void
    {
        $admin = $this->actingAsAdmin();
        $alpha = Contact::query()->create([
            'company_name' => 'Alpha Co',
            'company_id' => '801',
            'company_address' => 'Vilnius',
        ]);
        $zeta = Contact::query()->create([
            'company_name' => 'Zeta Co',
            'company_id' => '802',
            'company_address' => 'Kaunas',
        ]);

        Invoice::query()->create([
            'contact_id' => $zeta->getKey(),
            'invoice_number' => 'INV-ZETA',
            'invoice_date' => '2026-11-01',
            'upload_date' => '2026-11-01',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 80,
            'vat' => 0,
            'sum_inc_vat' => 80,
            'payment_term' => 10,
            'paid_amount' => 0,
            'paid' => false,
        ]);
        Invoice::query()->create([
            'contact_id' => $alpha->getKey(),
            'invoice_number' => 'INV-ALPHA',
            'invoice_date' => '2026-11-20',
            'upload_date' => '2026-11-20',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 40,
            'vat' => 0,
            'sum_inc_vat' => 40,
            'payment_term' => 30,
            'paid_amount' => 40,
            'paid' => true,
        ]);

        $component = Livewire::test(OpenInvoices::class)
            ->call('setSide', OpenInvoicesReportBuilder::SIDE_CHART)
            ->set('data.month', 'any')
            ->set('data.from', null)
            ->set('data.until', null)
            ->set('data.date_basis', InvoicesChartReportBuilder::DATE_BASIS_INVOICE)
            ->assertSee('INV-ZETA')
            ->assertSee('INV-ALPHA')
            ->call('setChartStatus', InvoicesChartReportBuilder::STATUS_PAID)
            ->assertSee('INV-ALPHA')
            ->assertDontSee('INV-ZETA')
            ->call('setChartStatus', InvoicesChartReportBuilder::STATUS_LATE)
            ->assertSee('INV-ZETA')
            ->assertSee('late')
            ->assertDontSee('INV-ALPHA')
            ->call('setChartStatus', InvoicesChartReportBuilder::STATUS_ALL)
            ->call('sortChartBy', 'company')
            ->assertSeeInOrder(['INV-ALPHA', 'INV-ZETA'])
            ->call('sortChartBy', 'company')
            ->assertSeeInOrder(['INV-ZETA', 'INV-ALPHA'])
            ->call('sortChartBy', 'amount')
            ->assertSet('chartSort', 'amount')
            ->assertSet('chartSortDirection', 'desc')
            ->assertSeeInOrder(['INV-ZETA', 'INV-ALPHA']);

        $this->assertSame('amount', $component->get('chartSort'));
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-open-invoices@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }
}
