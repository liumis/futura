<?php

namespace Tests\Feature;

use App\Enums\InvoiceLanguage;
use App\Models\CompanySetting;
use App\Models\IncomeType;
use App\Models\Invoice;
use App\Models\InvoiceSeries;
use App\Models\SharepointSetting;
use App\Models\User;
use App\Models\VatRate;
use App\Services\ManualSalesInvoiceCreator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ManualSalesInvoiceCreatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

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

        CompanySetting::instance()->update([
            'company_name' => 'Futura Textiles Europe, UAB',
            'company_id' => '306740042',
            'company_vat' => 'LT100016500314',
            'company_address' => 'Vilnius',
            'company_email' => 'info@example.com',
            'company_phone' => '+370',
        ]);

        Http::fake([
            'login.microsoftonline.com/*' => Http::response([
                'access_token' => 'token',
                'expires_in' => 3600,
            ], 200),
            'graph.microsoft.com/*' => Http::response([
                'id' => 'item-1',
                'webUrl' => 'https://sharepoint.example/invoices/file.pdf',
                'name' => 'file.pdf',
            ], 200),
        ]);
    }

    public function test_normalize_lines_skips_blank_and_computes_totals(): void
    {
        $lines = ManualSalesInvoiceCreator::normalizeLines([
            ['description' => '  ', 'quantity' => 1, 'unit_price' => 10],
            ['description' => 'Consulting', 'quantity' => 2, 'unit_price' => 50],
            ['description' => 'Zero', 'quantity' => 0, 'unit_price' => 10],
        ]);

        $this->assertCount(1, $lines);
        $this->assertSame('Consulting', $lines[0]['description']);
        $this->assertSame(2.0, $lines[0]['quantity']);
        $this->assertSame(50.0, $lines[0]['unit_price']);
        $this->assertSame(100.0, $lines[0]['line_total']);
    }

    public function test_creates_service_invoice_with_next_series_number_and_sales_lines(): void
    {
        Role::findOrCreate('admin');
        Role::findOrCreate('customer');

        $admin = User::factory()->create(['email' => 'admin-manual-sales@example.com']);
        $admin->assignRole('admin');
        $this->actingAs($admin);

        $customer = User::factory()->create([
            'company_name' => 'Buyer UAB',
            'company_country' => 'Lithuania',
            'invoice_language' => InvoiceLanguage::Lithuanian->value,
            'export' => false,
        ]);
        $customer->assignRole('customer');

        IncomeType::query()->create(['name' => 'Paslaugos']);
        IncomeType::query()->create(['name' => 'Prekės']);
        VatRate::query()->create(['classificator' => 'PVM1', 'rate' => 21, 'description' => 'Standard']);

        $series = InvoiceSeries::query()->create([
            'prefix' => 'FTE',
            'first_item_no' => 200,
            'is_default' => true,
        ]);

        Invoice::query()->create([
            'invoice_series_id' => $series->id,
            'series_number' => 200,
            'invoice_number' => 'FTE0200',
            'invoice_date' => '2026-01-01',
            'upload_date' => '2026-01-01',
            'uploaded_by' => $admin->id,
            'pdf_path' => '',
            'sum_without_vat' => 10,
            'vat' => 2.1,
            'sum_inc_vat' => 12.1,
        ]);

        $invoice = ManualSalesInvoiceCreator::create($customer, [
            [
                'description' => 'Consulting services',
                'quantity' => 2,
                'unit_price' => 50,
            ],
        ], [
            'income_type_id' => Invoice::servicesIncomeTypeId(),
            'invoice_language' => InvoiceLanguage::English->value,
        ]);

        $this->assertSame('FTE0201', $invoice->invoice_number);
        $this->assertSame(201, (int) $invoice->series_number);
        $this->assertNull($invoice->order_id);
        $this->assertTrue($invoice->isServiceSalesInvoice());
        $this->assertTrue($invoice->hasManualSalesLines());
        $this->assertSame(100.0, (float) $invoice->sum_without_vat);
        $this->assertSame(21.0, (float) $invoice->vat);
        $this->assertSame(121.0, (float) $invoice->sum_inc_vat);
        $this->assertCount(1, $invoice->salesLines());
        $this->assertSame('Consulting services', $invoice->salesLines()[0]['description']);
        $this->assertNotNull($invoice->sharepoint_item_id);
        $this->assertNotEmpty($invoice->sharepointFiles());

        $invoice->load('financeLines.invoiceCode');
        $byCode = $invoice->financeLines->keyBy(fn ($line) => $line->invoiceCode->code);
        $this->assertSame(121.0, (float) $byCode['2410']->debit);
        $this->assertSame(100.0, (float) $byCode['5001']->credit);
        $this->assertSame(21.0, (float) $byCode['4492']->credit);
        $this->assertFalse($byCode->has('5000'));
    }
}
