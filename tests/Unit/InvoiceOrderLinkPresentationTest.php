<?php

namespace Tests\Unit;

use App\Enums\BankStatementDirection;
use App\Enums\OrderStatus;
use App\Models\BankStatementImport;
use App\Models\BankStatementTransaction;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use App\Services\InvoicePdfGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceOrderLinkPresentationTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_linked_order_uses_standalone_invoice_preview(): void
    {
        $customer = User::factory()->create([
            'company_name' => 'Futura Textiles Europe, UAB',
            'name' => 'UAB Futura Textiles Europe',
        ]);
        $order = Order::factory()->create([
            'user_id' => $customer->getKey(),
            'status' => OrderStatus::Completed,
            'amount' => 273,
            'shipping_cost' => 0,
            'order_date' => '2026-12-07',
        ]);
        $contact = Contact::query()->create([
            'company_name' => 'UAB Futura Textiles Europe',
            'company_id' => '306740042',
            'company_address' => 'Šiauliai',
        ]);
        $admin = User::factory()->create();
        $invoice = Invoice::query()->create([
            'order_id' => $order->getKey(),
            'contact_id' => $contact->getKey(),
            'invoice_number' => 'FTE0202',
            'invoice_date' => '2026-12-07',
            'upload_date' => '2026-12-07',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 273,
            'vat' => 1300,
            'sum_inc_vat' => 1573,
        ]);

        $data = InvoicePdfGenerator::buildInvoiceData($invoice->fresh(['order.orderItems', 'order.user', 'contact', 'vatRate']));

        $this->assertNull($data['orderNumber']);
        $this->assertNotEmpty($data['lines']);
        $this->assertSame(273.0, (float) $data['sumWithoutVat']);
        $this->assertSame(1573.0, (float) $data['sumIncVat']);
    }

    public function test_sales_invoice_counterpart_ignores_bank_payer_name(): void
    {
        $customer = User::factory()->create([
            'company_name' => 'Futura Textiles Europe, UAB',
        ]);
        $order = Order::factory()->create([
            'user_id' => $customer->getKey(),
            'status' => OrderStatus::Completed,
            'amount' => 1573,
            'order_date' => '2026-12-07',
        ]);
        $own = Contact::query()->create([
            'company_name' => 'Futura Textiles Europe, UAB',
            'company_id' => '306740042',
            'company_address' => 'Šiauliai',
        ]);
        $admin = User::factory()->create();
        $invoice = Invoice::query()->create([
            'order_id' => $order->getKey(),
            'contact_id' => $own->getKey(),
            'invoice_number' => 'FTE0202',
            'invoice_date' => '2026-12-07',
            'upload_date' => '2026-12-07',
            'uploaded_by' => $admin->getKey(),
            'pdf_path' => '',
            'sum_without_vat' => 273,
            'vat' => 1300,
            'sum_inc_vat' => 1573,
            'income_type_id' => null,
            'expense_type_id' => null,
        ]);

        $import = BankStatementImport::query()->create([
            'original_filename' => 'pay.xml',
            'content_hash' => 'hash-uogos-payer',
            'transaction_count' => 1,
            'imported_count' => 1,
            'skipped_count' => 0,
        ]);
        $tx = BankStatementTransaction::query()->create([
            'bank_statement_import_id' => $import->getKey(),
            'invoice_id' => $invoice->getKey(),
            'fingerprint' => 'uogos-pay-1',
            'month_key' => '2026-12',
            'booking_date' => '2026-12-10',
            'direction' => BankStatementDirection::Credit,
            'amount' => 1573,
            'currency' => 'EUR',
            'account_iban' => 'LT121000011101001000',
            'counterpart_name' => 'Uogos, MB',
            'description' => 'FTE0202',
        ]);
        $invoice->bankStatementTransactionLinks()->attach($tx->getKey(), ['amount' => 1573]);

        $this->assertSame('—', $invoice->fresh()->counterpartLabel());
    }
}
