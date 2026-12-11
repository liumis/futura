<?php

namespace Tests\Unit;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceDisplayFileUrlTest extends TestCase
{
    use RefreshDatabase;

    public function test_language_url_falls_back_to_bilingual_primary_sharepoint_file(): void
    {
        $admin = User::factory()->create();
        $order = Order::factory()->create();
        $invoice = Invoice::query()->create([
            'order_id' => $order->id,
            'invoice_number' => 'FTE-LANG-1',
            'invoice_date' => '2026-12-01',
            'upload_date' => '2026-12-01',
            'uploaded_by' => $admin->id,
            'pdf_path' => '',
            'sum_without_vat' => 100,
            'vat' => 0,
            'sum_inc_vat' => 100,
            'sharepoint_web_url' => 'https://sharepoint.example/FTE-LANG-1.pdf',
            'sharepoint_files' => [
                [
                    'lang' => 'bi',
                    'name' => 'FTE-LANG-1.pdf',
                    'web_url' => 'https://sharepoint.example/FTE-LANG-1.pdf',
                    'item_id' => 'bi-item',
                ],
            ],
        ]);

        $this->assertSame('https://sharepoint.example/FTE-LANG-1.pdf', $invoice->displayFileUrl());
        $this->assertSame('https://sharepoint.example/FTE-LANG-1.pdf', $invoice->displayFileUrl('lt'));
        $this->assertSame('https://sharepoint.example/FTE-LANG-1.pdf', $invoice->displayFileUrl('en'));
    }

    public function test_open_document_links_html_skips_pdf_without_sharepoint(): void
    {
        $admin = User::factory()->create();
        $order = Order::factory()->create();
        $invoice = Invoice::query()->create([
            'order_id' => $order->id,
            'invoice_number' => 'FTE-LANG-2',
            'invoice_date' => '2026-12-01',
            'upload_date' => '2026-12-01',
            'uploaded_by' => $admin->id,
            'pdf_path' => '',
            'sum_without_vat' => 50,
            'vat' => 0,
            'sum_inc_vat' => 50,
        ]);

        $html = $invoice->openDocumentLinksHtml();

        $this->assertStringContainsString('FTE-LANG-2', $html);
        $this->assertStringContainsString('title="Open invoice"', $html);
        $this->assertStringContainsString('edit_invoice='.$invoice->getKey(), $html);
        $this->assertStringContainsString('title="Open order"', $html);
        $this->assertStringNotContainsString('title="Edit invoice"', $html);
        $this->assertStringNotContainsString('>PDF</a>', $html);
        $this->assertStringNotContainsString('/invoices/'.$invoice->getKey().'/file', $html);
        $this->assertStringNotContainsString('>LT</a>', $html);
        $this->assertStringNotContainsString('>EN</a>', $html);
    }

    public function test_open_document_links_html_uses_sharepoint_only(): void
    {
        $admin = User::factory()->create();
        $order = Order::factory()->create();
        $invoice = Invoice::query()->create([
            'order_id' => $order->id,
            'invoice_number' => 'FTE-LANG-3',
            'invoice_date' => '2026-12-01',
            'upload_date' => '2026-12-01',
            'uploaded_by' => $admin->id,
            'pdf_path' => '',
            'sum_without_vat' => 50,
            'vat' => 0,
            'sum_inc_vat' => 50,
            'sharepoint_web_url' => 'https://sharepoint.example/FTE-LANG-3.pdf',
            'sharepoint_files' => [
                [
                    'lang' => 'bi',
                    'name' => 'FTE-LANG-3.pdf',
                    'web_url' => 'https://sharepoint.example/FTE-LANG-3.pdf',
                    'item_id' => 'bi-item',
                ],
            ],
        ]);

        $html = $invoice->openDocumentLinksHtml();

        $this->assertStringContainsString('title="Open invoice"', $html);
        $this->assertStringContainsString('title="Open invoice PDF on SharePoint"', $html);
        $this->assertStringContainsString('title="Open order"', $html);
        $this->assertStringContainsString('https://sharepoint.example/FTE-LANG-3.pdf', $html);
        $this->assertStringNotContainsString('title="Edit invoice"', $html);
        $this->assertStringNotContainsString('>PDF</a>', $html);
        $this->assertStringNotContainsString('/invoices/'.$invoice->getKey().'/file', $html);
        $this->assertStringNotContainsString('>LT</a>', $html);
        $this->assertStringNotContainsString('>EN</a>', $html);
    }

    public function test_primary_sharepoint_url_rejects_local_app_urls(): void
    {
        $admin = User::factory()->create();
        $order = Order::factory()->create();
        $invoice = Invoice::query()->create([
            'order_id' => $order->id,
            'invoice_number' => 'FTE-LOCAL',
            'invoice_date' => '2026-12-01',
            'upload_date' => '2026-12-01',
            'uploaded_by' => $admin->id,
            'pdf_path' => '',
            'sum_without_vat' => 10,
            'vat' => 0,
            'sum_inc_vat' => 10,
            'sharepoint_web_url' => url('/invoices/1/file'),
        ]);

        $this->assertNull($invoice->primarySharepointUrl());
        $this->assertNull($invoice->displayFileUrl());
        $this->assertStringNotContainsString('/invoices/', $invoice->openDocumentLinksHtml());
    }

    public function test_display_file_url_never_returns_internal_route(): void
    {
        $admin = User::factory()->create();
        $order = Order::factory()->create();
        $invoice = Invoice::query()->create([
            'order_id' => $order->id,
            'invoice_number' => 'FTE-NO-SP',
            'invoice_date' => '2026-12-01',
            'upload_date' => '2026-12-01',
            'uploaded_by' => $admin->id,
            'pdf_path' => '',
            'sum_without_vat' => 10,
            'vat' => 0,
            'sum_inc_vat' => 10,
        ]);

        $this->assertNull($invoice->displayFileUrl());
        $this->assertNull($invoice->displayFileUrl('lt'));
        $this->assertStringContainsString('/invoices/'.$invoice->getKey().'/file', $invoice->localFileRouteUrl());
    }
}
