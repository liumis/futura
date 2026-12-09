<?php

namespace Tests\Unit;

use App\Enums\InvoiceLanguage;
use App\Models\Invoice;
use App\Models\VatRate;
use App\Services\InvoicePdfTranslator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoicePdfLegalLinesTest extends TestCase
{
    use RefreshDatabase;

    public function test_zero_rate_pvm13_attaches_both_lt_and_en_legal_lines(): void
    {
        $vatRate = VatRate::query()->create([
            'classificator' => 'PVM13',
            'rate' => 0,
            'description' => 'Į ES teikiamos prekės 0%',
        ]);

        $lines = InvoicePdfTranslator::legalLines($vatRate, InvoiceLanguage::English);

        $this->assertSame([
            'PVM įstatymo 49 str. 1 dalį arba ES Direktyvos 2006/112/EB 138 (1) straipsnis 0% tarifas.',
            'Directive 2006/112/EC Article 138 (1) VAT 0% (reverse charge)',
        ], $lines);
    }

    public function test_sales_invoice_with_zero_vat_and_no_rate_still_gets_legal_lines(): void
    {
        $invoice = new Invoice([
            'invoice_number' => 'FTE0999',
            'vat' => 0,
            'sum_without_vat' => 100,
            'sum_inc_vat' => 100,
        ]);

        $lines = InvoicePdfTranslator::legalLines(null, InvoiceLanguage::Lithuanian, $invoice);

        $this->assertCount(2, $lines);
        $this->assertStringContainsString('49 str.', $lines[0]);
        $this->assertStringContainsString('Directive 2006/112/EC', $lines[1]);
    }

    public function test_standard_pvm1_does_not_get_zero_rate_legal_lines(): void
    {
        $vatRate = VatRate::query()->create([
            'classificator' => 'PVM1',
            'rate' => 21,
            'description' => 'Standard',
        ]);

        $invoice = new Invoice([
            'invoice_number' => 'LOCAL-1',
            'vat' => 21,
            'sum_without_vat' => 100,
            'sum_inc_vat' => 121,
        ]);

        $this->assertSame(
            ['Standard'],
            InvoicePdfTranslator::legalLines($vatRate, InvoiceLanguage::English, $invoice),
        );
    }
}
