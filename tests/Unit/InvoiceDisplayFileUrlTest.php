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

    public function test_language_url_does_not_fall_back_to_other_language_sharepoint_file(): void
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
            'sharepoint_web_url' => 'https://sharepoint.example/en-only.pdf',
            'sharepoint_files' => [
                [
                    'lang' => 'en',
                    'name' => 'FTE-LANG-1-EN.pdf',
                    'web_url' => 'https://sharepoint.example/en.pdf',
                    'item_id' => 'en-item',
                ],
            ],
        ]);

        $this->assertSame('https://sharepoint.example/en.pdf', $invoice->displayFileUrl('en'));
        $this->assertSame(
            route('invoices.file', ['invoice' => $invoice->getKey(), 'lang' => 'lt']),
            $invoice->displayFileUrl('lt'),
        );
        $this->assertStringNotContainsString('en.pdf', (string) $invoice->displayFileUrl('lt'));
    }

    public function test_open_document_links_html_includes_lt_and_en(): void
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
        $this->assertStringNotContainsString('title="Open invoice"', $html);
        $this->assertStringContainsString('title="Edit invoice"', $html);
        $this->assertStringContainsString('edit_invoice='.$invoice->getKey(), $html);
        $this->assertStringContainsString('>LT</a>', $html);
        $this->assertStringContainsString('>EN</a>', $html);
        $this->assertStringContainsString('lang=lt', $html);
        $this->assertStringContainsString('lang=en', $html);
    }

    public function test_open_document_links_html_prefers_sharepoint_language_urls(): void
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
            'sharepoint_web_url' => 'https://sharepoint.example/FTE-LANG-3-LT.pdf',
            'sharepoint_files' => [
                [
                    'lang' => 'lt',
                    'name' => 'FTE-LANG-3-LT.pdf',
                    'web_url' => 'https://sharepoint.example/FTE-LANG-3-LT.pdf',
                    'item_id' => 'lt-item',
                ],
                [
                    'lang' => 'en',
                    'name' => 'FTE-LANG-3-EN.pdf',
                    'web_url' => 'https://sharepoint.example/FTE-LANG-3-EN.pdf',
                    'item_id' => 'en-item',
                ],
            ],
        ]);

        $html = $invoice->openDocumentLinksHtml();

        $this->assertStringContainsString('FTE-LANG-3', $html);
        $this->assertStringNotContainsString('title="Open invoice"', $html);
        $this->assertStringContainsString('title="Edit invoice"', $html);
        $this->assertStringContainsString('edit_invoice='.$invoice->getKey(), $html);
        $this->assertStringContainsString('https://sharepoint.example/FTE-LANG-3-LT.pdf', $html);
        $this->assertStringContainsString('https://sharepoint.example/FTE-LANG-3-EN.pdf', $html);
        $this->assertStringNotContainsString('/invoices/'.$invoice->getKey().'/file', $html);
        $this->assertStringNotContainsString('lang=lt', $html);
        $this->assertStringNotContainsString('lang=en', $html);
    }
}
