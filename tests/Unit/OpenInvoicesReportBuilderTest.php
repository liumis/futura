<?php

namespace Tests\Unit;

use App\Models\Contact;
use App\Models\Invoice;
use App\Models\User;
use App\Services\OpenInvoicesReportBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class OpenInvoicesReportBuilderTest extends TestCase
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

    public function test_receivable_side_lists_open_sales_invoices_most_overdue_first(): void
    {
        $admin = User::factory()->create();
        $customer = $this->contact('REMVESTA');
        $supplier = $this->contact('Supplier Co');

        $overdue = $this->invoice($admin, $customer, [
            'invoice_number' => 'FTE-100',
            'invoice_date' => '2026-10-01',
            'payment_term' => 30,
            'sum_inc_vat' => 200,
        ]);
        $soon = $this->invoice($admin, $customer, [
            'invoice_number' => 'FTE-101',
            'invoice_date' => '2026-12-01',
            'payment_term' => 30,
            'sum_inc_vat' => 80,
            'paid_amount' => 20,
        ]);
        $this->invoice($admin, $supplier, [
            'invoice_number' => 'SUP-9',
            'invoice_date' => '2026-11-01',
            'payment_term' => 14,
            'sum_inc_vat' => 50,
        ]);
        $this->invoice($admin, $customer, [
            'invoice_number' => 'FTE-PAID',
            'invoice_date' => '2026-11-01',
            'paid' => true,
            'paid_amount' => 100,
            'sum_inc_vat' => 100,
        ]);
        $this->invoice($admin, $customer, [
            'invoice_number' => 'FTE-DRAFT',
            'invoice_date' => '2026-11-01',
            'is_draft' => true,
            'sum_inc_vat' => 90,
        ]);
        $this->invoice($admin, $customer, [
            'invoice_number' => 'Tarp savo sąskaitų',
            'invoice_date' => '2026-11-01',
            'is_own_account' => true,
            'sum_inc_vat' => 40,
        ]);

        $report = OpenInvoicesReportBuilder::build(
            OpenInvoicesReportBuilder::SIDE_RECEIVABLE,
            OpenInvoicesReportBuilder::BUCKET_ALL,
        );

        $this->assertSame(2, $report['open_count']);
        $this->assertSame(1, $report['overdue_count']);
        $this->assertSame(1, $report['due_soon_count']);
        $this->assertSame(260.0, $report['open_total']);
        $this->assertSame(200.0, $report['overdue_total']);
        $this->assertSame(60.0, $report['due_soon_total']);
        $this->assertSame('Still to collect', $report['still_label']);
        $this->assertSame(['FTE-100', 'FTE-101'], array_column($report['rows'], 'number'));
        $this->assertSame('56 overdue', $report['rows'][0]['days_label']);
        $this->assertSame('5 left', $report['rows'][1]['days_label']);
        $this->assertSame(20.0, $report['rows'][1]['paid']);
        $this->assertSame(60.0, $report['rows'][1]['outstanding']);
        $this->assertSame((int) $overdue->getKey(), $report['rows'][0]['id']);
        $this->assertSame((int) $soon->getKey(), $report['rows'][1]['id']);
    }

    public function test_payable_side_and_aging_bucket_filter_rows(): void
    {
        $admin = User::factory()->create();
        $supplier = $this->contact('Yarn Ltd');

        $this->invoice($admin, $supplier, [
            'invoice_number' => 'SUP-OLD',
            'invoice_date' => '2026-08-01',
            'payment_term' => 30,
            'sum_inc_vat' => 300,
        ]);
        $this->invoice($admin, $supplier, [
            'invoice_number' => 'SUP-MID',
            'invoice_date' => '2026-10-20',
            'payment_term' => 30,
            'sum_inc_vat' => 70,
        ]);
        $this->invoice($admin, $supplier, [
            'invoice_number' => 'SUP-NEW',
            'invoice_date' => '2026-12-10',
            'payment_term' => 30,
            'sum_inc_vat' => 40,
        ]);

        $all = OpenInvoicesReportBuilder::build(
            OpenInvoicesReportBuilder::SIDE_PAYABLE,
            OpenInvoicesReportBuilder::BUCKET_ALL,
        );
        $late = OpenInvoicesReportBuilder::build(
            OpenInvoicesReportBuilder::SIDE_PAYABLE,
            OpenInvoicesReportBuilder::BUCKET_61,
        );
        $current = OpenInvoicesReportBuilder::build(
            OpenInvoicesReportBuilder::SIDE_PAYABLE,
            OpenInvoicesReportBuilder::BUCKET_CURRENT,
        );

        $this->assertSame(3, $all['open_count']);
        $this->assertSame('Still to pay', $all['still_label']);
        $this->assertSame(1, $all['buckets'][OpenInvoicesReportBuilder::BUCKET_61]);
        $this->assertSame(1, $all['buckets'][OpenInvoicesReportBuilder::BUCKET_31_60]);
        $this->assertSame(1, $all['buckets'][OpenInvoicesReportBuilder::BUCKET_CURRENT]);
        $this->assertSame(['SUP-OLD'], array_column($late['rows'], 'number'));
        $this->assertSame(['SUP-NEW'], array_column($current['rows'], 'number'));
        $this->assertSame(3, $late['open_count']);
        $this->assertSame(410.0, $late['open_total']);
        $this->assertTrue($all['rows'][2]['payable']);
    }

    public function test_due_soon_and_late_buckets_use_ten_day_window(): void
    {
        $admin = User::factory()->create();
        $supplier = $this->contact('Soon Ltd');

        $this->invoice($admin, $supplier, [
            'invoice_number' => 'SUP-SOON',
            'invoice_date' => '2026-12-20',
            'payment_term' => 12,
            'sum_inc_vat' => 80,
        ]);
        $this->invoice($admin, $supplier, [
            'invoice_number' => 'SUP-LATER',
            'invoice_date' => '2026-12-20',
            'payment_term' => 30,
            'sum_inc_vat' => 90,
        ]);
        $this->invoice($admin, $supplier, [
            'invoice_number' => 'SUP-LATE',
            'invoice_date' => '2026-10-01',
            'payment_term' => 14,
            'sum_inc_vat' => 50,
        ]);

        $soon = OpenInvoicesReportBuilder::build(
            OpenInvoicesReportBuilder::SIDE_PAYABLE,
            OpenInvoicesReportBuilder::BUCKET_DUE_SOON,
        );
        $late = OpenInvoicesReportBuilder::build(
            OpenInvoicesReportBuilder::SIDE_PAYABLE,
            OpenInvoicesReportBuilder::BUCKET_LATE,
        );

        $this->assertSame(['SUP-SOON'], array_column($soon['rows'], 'number'));
        $this->assertSame('6 left', $soon['rows'][0]['days_label']);
        $this->assertSame(1, $soon['due_soon_count']);
        $this->assertSame(['SUP-LATE'], array_column($late['rows'], 'number'));
        $this->assertSame(1, $late['overdue_count']);
    }

    private function contact(string $name): Contact
    {
        return Contact::query()->create([
            'company_name' => $name,
            'company_id' => (string) random_int(100000, 999999),
            'company_address' => 'Vilnius',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function invoice(User $admin, Contact $contact, array $overrides = []): Invoice
    {
        $sum = (float) ($overrides['sum_inc_vat'] ?? 100);

        return Invoice::query()->create(array_merge([
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'INV-OPEN',
            'invoice_date' => '2026-12-01',
            'upload_date' => '2026-12-01',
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
