<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\OpenInvoices;
use App\Filament\Admin\Pages\ReportsInvoicesChart;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use App\Services\InvoicesChartReportBuilder;
use App\Services\OpenInvoicesReportBuilder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReportsInvoicesChartTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_open_invoices_chart(): void
    {
        $this->actingAsAdmin();

        $this->get('/reports-invoices-chart')
            ->assertRedirect();

        Livewire::test(ReportsInvoicesChart::class)
            ->assertRedirect();
    }

    public function test_builder_groups_by_payment_due_date_for_cashflow(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Cashflow Co',
            'company_id' => '444',
            'company_address' => 'Vilnius',
            'company_country' => 'Lithuania',
        ]);

        // Invoice 2026-09-01 + 14 days => due 2026-09-15
        $this->makeInvoice($admin, $contact, [
            'invoice_number' => 'INV-DUE-UNPAID',
            'invoice_date' => '2026-09-01',
            'sum_inc_vat' => 120,
            'paid_amount' => 0,
            'paid' => false,
            'payment_term' => 14,
        ]);
        // Invoice 2026-09-01 + 30 days => due 2026-10-01 (outside Sep range)
        $this->makeInvoice($admin, $contact, [
            'invoice_number' => 'INV-DUE-OCT',
            'invoice_date' => '2026-09-01',
            'sum_inc_vat' => 50,
            'paid_amount' => 0,
            'paid' => false,
            'payment_term' => 30,
        ]);
        // Paid invoice still lands on due day but not in "still to pay"
        $this->makeInvoice($admin, $contact, [
            'invoice_number' => 'INV-DUE-PAID',
            'invoice_date' => '2026-09-05',
            'sum_inc_vat' => 40,
            'paid_amount' => 40,
            'paid' => true,
            'payment_term' => 10,
        ]);

        $byInvoice = InvoicesChartReportBuilder::build(
            '2026-09-01',
            '2026-09-30',
            InvoicesChartReportBuilder::STATUS_ALL,
            InvoicesChartReportBuilder::LATE_ANY,
            null,
            null,
            null,
            InvoicesChartReportBuilder::DATE_BASIS_INVOICE,
        );
        $this->assertSame(3, $byInvoice['invoice_count']);
        $this->assertSame(InvoicesChartReportBuilder::DATE_BASIS_INVOICE, $byInvoice['date_basis']);

        $byDue = InvoicesChartReportBuilder::build(
            '2026-09-01',
            '2026-09-30',
            InvoicesChartReportBuilder::STATUS_ALL,
            InvoicesChartReportBuilder::LATE_ANY,
            null,
            null,
            null,
            InvoicesChartReportBuilder::DATE_BASIS_DUE,
        );

        $this->assertSame(InvoicesChartReportBuilder::DATE_BASIS_DUE, $byDue['date_basis']);
        $this->assertSame('Invoices by payment due date', $byDue['title']);
        // Oct-due invoice excluded from September due-date window
        $this->assertSame(2, $byDue['invoice_count']);
        $this->assertSame(120.0, $byDue['due_to_pay_total']);
        $this->assertSame(40.0, $byDue['paid_total']);

        // Both remaining invoices due on 2026-09-15 (Sep 1+14 unpaid, Sep 5+10 paid)
        $this->assertCount(1, $byDue['days']);
        $this->assertSame('2026-09-15', $byDue['days'][0]['day']);
        $this->assertSame(120.0, $byDue['days'][0]['due_to_pay']);
        $this->assertSame(40.0, $byDue['days'][0]['paid']);

        $this->assertCount(2, $byDue['rows']);
        $this->assertSame('2026-09-15', $byDue['rows'][0]['due_date']);
        $this->assertSame('2026-09-15', $byDue['rows'][1]['due_date']);
        $numbers = collect($byDue['rows'])->pluck('number')->all();
        $this->assertContains('INV-DUE-UNPAID', $numbers);
        $this->assertContains('INV-DUE-PAID', $numbers);
        $this->assertNotContains('INV-DUE-OCT', $numbers);
    }

    public function test_builder_groups_paid_partly_and_unpaid_totals(): void
    {
        $admin = $this->actingAsAdmin();

        $lithuania = Contact::query()->create([
            'company_name' => 'LT Customer',
            'company_id' => '111',
            'company_address' => 'Vilnius',
            'company_country' => 'Lithuania',
        ]);
        $germany = Contact::query()->create([
            'company_name' => 'DE Customer',
            'company_id' => '222',
            'company_address' => 'Berlin',
            'company_country' => 'Germany',
        ]);

        $this->makeInvoice($admin, $lithuania, [
            'invoice_number' => 'INV-PAID',
            'invoice_date' => '2026-09-05',
            'sum_inc_vat' => 100,
            'paid_amount' => 100,
            'paid' => true,
            'payment_term' => 14,
        ]);
        $this->makeInvoice($admin, $lithuania, [
            'invoice_number' => 'INV-PART',
            'invoice_date' => '2026-09-10',
            'sum_inc_vat' => 200,
            'paid_amount' => 50,
            'paid' => false,
            'payment_term' => 14,
        ]);
        $this->makeInvoice($admin, $germany, [
            'invoice_number' => 'INV-UNPAID',
            'invoice_date' => '2026-08-01',
            'sum_inc_vat' => 80,
            'paid_amount' => 0,
            'paid' => false,
            'payment_term' => 7,
        ]);

        $all = InvoicesChartReportBuilder::build('2026-08-01', '2026-09-30');

        $this->assertSame(3, $all['invoice_count']);
        $this->assertSame(1, $all['paid_count']);
        $this->assertSame(1, $all['partly_paid_count']);
        $this->assertSame(1, $all['unpaid_count']);
        $this->assertSame(100.0, $all['paid_total']);
        $this->assertSame(200.0, $all['partly_paid_total']);
        $this->assertSame(80.0, $all['unpaid_total']);
        $this->assertSame(230.0, $all['outstanding_total']);
        $this->assertCount(3, $all['days']);
        $this->assertSame('2026-08-01', $all['days'][0]['day']);
        $this->assertSame(80.0, $all['days'][0]['unpaid']);

        $unpaidOnly = InvoicesChartReportBuilder::build(
            '2026-08-01',
            '2026-09-30',
            InvoicesChartReportBuilder::STATUS_UNPAID,
        );
        $this->assertSame(1, $unpaidOnly['invoice_count']);
        $this->assertSame(80.0, $unpaidOnly['unpaid_total']);

        $byCountry = InvoicesChartReportBuilder::build(
            '2026-08-01',
            '2026-09-30',
            InvoicesChartReportBuilder::STATUS_ALL,
            InvoicesChartReportBuilder::LATE_ANY,
            null,
            'Germany',
        );
        $this->assertSame(1, $byCountry['invoice_count']);
        $this->assertSame(80.0, $byCountry['unpaid_total']);

        $byContact = InvoicesChartReportBuilder::build(
            '2026-08-01',
            '2026-09-30',
            InvoicesChartReportBuilder::STATUS_ALL,
            InvoicesChartReportBuilder::LATE_ANY,
            $lithuania->getKey(),
        );
        $this->assertSame(2, $byContact['invoice_count']);

        // INV-UNPAID due 2026-08-08; as of 2026-10-01 => 54 days late
        $late = InvoicesChartReportBuilder::build(
            '2026-08-01',
            '2026-09-30',
            InvoicesChartReportBuilder::STATUS_ALL,
            '30',
            null,
            null,
            '2026-10-01',
        );
        $this->assertSame(1, $late['invoice_count']);
        $this->assertSame(80.0, $late['unpaid_total']);

        $lateStatus = InvoicesChartReportBuilder::build(
            '2026-08-01',
            '2026-09-30',
            InvoicesChartReportBuilder::STATUS_LATE,
            InvoicesChartReportBuilder::LATE_ANY,
            null,
            null,
            '2026-10-01',
        );
        $this->assertSame(2, $lateStatus['invoice_count']);
        $this->assertEqualsCanonicalizing(['INV-UNPAID', 'INV-PART'], collect($lateStatus['rows'])->pluck('number')->all());
        $this->assertTrue(collect($lateStatus['rows'])->every(fn (array $row): bool => $row['late'] === true));
        $unpaidLate = collect($lateStatus['rows'])->firstWhere('number', 'INV-UNPAID');
        $this->assertSame(54, $unpaidLate['days_late']);
        $this->assertSame('Late 54d', $unpaidLate['due_label']);
        $this->assertSame('late', $unpaidLate['due_tone']);

        $this->makeInvoice($admin, $lithuania, [
            'invoice_number' => 'INV-SOON',
            'invoice_date' => '2026-09-20',
            'sum_inc_vat' => 30,
            'paid_amount' => 0,
            'paid' => false,
            'payment_term' => 14,
        ]);
        $soon = InvoicesChartReportBuilder::build(
            '2026-08-01',
            '2026-09-30',
            InvoicesChartReportBuilder::STATUS_ALL,
            InvoicesChartReportBuilder::LATE_ANY,
            null,
            null,
            '2026-09-28',
        );
        $soonRow = collect($soon['rows'])->firstWhere('number', 'INV-SOON');
        $this->assertSame(6, $soonRow['days_until_due']);
        $this->assertSame('Left 6d', $soonRow['due_label']);
        $this->assertSame('soon', $soonRow['due_tone']);

        $this->makeInvoice($admin, $lithuania, [
            'invoice_number' => 'FTE-INCOME',
            'invoice_date' => '2026-09-12',
            'sum_inc_vat' => 60,
            'paid_amount' => 0,
            'paid' => false,
            'payment_term' => 14,
        ]);

        $income = InvoicesChartReportBuilder::build(
            '2026-08-01',
            '2026-09-30',
            InvoicesChartReportBuilder::STATUS_ALL,
            InvoicesChartReportBuilder::LATE_ANY,
            null,
            null,
            null,
            InvoicesChartReportBuilder::DATE_BASIS_INVOICE,
            InvoicesChartReportBuilder::DIRECTION_INCOME,
        );
        $this->assertSame(1, $income['invoice_count']);
        $this->assertSame('FTE-INCOME', $income['rows'][0]['number']);
        $this->assertSame('Income', $income['direction_label']);

        $expense = InvoicesChartReportBuilder::build(
            '2026-08-01',
            '2026-09-30',
            InvoicesChartReportBuilder::STATUS_ALL,
            InvoicesChartReportBuilder::LATE_ANY,
            null,
            null,
            null,
            InvoicesChartReportBuilder::DATE_BASIS_INVOICE,
            InvoicesChartReportBuilder::DIRECTION_EXPENSE,
        );
        $this->assertSame(4, $expense['invoice_count']);
        $this->assertNotContains('FTE-INCOME', collect($expense['rows'])->pluck('number')->all());
    }

    public function test_livewire_applies_status_filter(): void
    {
        $admin = $this->actingAsAdmin();
        $contact = Contact::query()->create([
            'company_name' => 'Filter Co',
            'company_id' => '333',
            'company_address' => 'Kaunas',
            'company_country' => 'Lithuania',
        ]);
        $this->makeInvoice($admin, $contact, [
            'invoice_number' => 'INV-LIVE',
            'invoice_date' => now()->startOfMonth()->toDateString(),
            'sum_inc_vat' => 55,
            'paid_amount' => 0,
            'paid' => false,
        ]);

        Livewire::test(OpenInvoices::class)
            ->call('setSide', OpenInvoicesReportBuilder::SIDE_CHART)
            ->assertSee('Invoices by payment due date')
            ->assertSee('All months')
            ->assertSee('This month')
            ->assertSee('Last month')
            ->set('data.date_basis', InvoicesChartReportBuilder::DATE_BASIS_INVOICE)
            ->assertSee('Invoices by payment status')
            ->set('data.status', InvoicesChartReportBuilder::STATUS_UNPAID)
            ->assertSee('Unpaid')
            ->set('data.late_days', '1')
            ->assertSee('days late')
            ->set('data.month', 'any')
            ->assertSet('data.from', null)
            ->assertSet('data.until', null);
    }

    private function actingAsAdmin(): User
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-invoices-chart@example.com']);
        $admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeInvoice(User $admin, Contact $contact, array $overrides = []): Invoice
    {
        $sum = (float) ($overrides['sum_inc_vat'] ?? 100);

        return Invoice::query()->create(array_merge([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-CHART',
            'invoice_date' => '2026-09-01',
            'upload_date' => '2026-09-01',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => round($sum / 1.21, 2),
            'vat' => round($sum - ($sum / 1.21), 2),
            'sum_inc_vat' => $sum,
            'payment_term' => 30,
            'paid_amount' => 0,
            'paid' => false,
        ], $overrides));
    }
}
