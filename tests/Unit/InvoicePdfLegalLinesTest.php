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

    public function test_zero_rate_pvm13_uses_english_legal_line_on_en_pdf(): void
    {
        $vatRate = VatRate::query()->create([
            'classificator' => 'PVM13',
            'rate' => 0,
            'description' => 'Į ES teikiamos prekės 0%',
        ]);

        $this->assertSame(
            ['Directive 2006/112/EC Article 138 (1) VAT 0% (reverse charge)'],
            InvoicePdfTranslator::legalLines($vatRate, InvoiceLanguage::English),
        );
    }

    public function test_zero_rate_pvm13_uses_lithuanian_legal_line_on_lt_pdf(): void
    {
        $vatRate = VatRate::query()->create([
            'classificator' => 'PVM13',
            'rate' => 0,
            'description' => 'Į ES teikiamos prekės 0%',
        ]);

        $this->assertSame(
            ['PVM įstatymo 49 str. 1 dalį arba ES Direktyvos 2006/112/EB 138 (1) straipsnis 0% tarifas.'],
            InvoicePdfTranslator::legalLines($vatRate, InvoiceLanguage::Lithuanian),
        );
    }

    public function test_bilingual_legal_lines_join_lt_and_en(): void
    {
        $vatRate = VatRate::query()->create([
            'classificator' => 'PVM13',
            'rate' => 0,
            'description' => 'Į ES teikiamos prekės 0%',
        ]);

        $lines = InvoicePdfTranslator::bilingualLegalLines($vatRate);

        $this->assertCount(1, $lines);
        $this->assertStringContainsString('49 str.', $lines[0]);
        $this->assertStringContainsString('Directive 2006/112/EC', $lines[0]);
        $this->assertStringContainsString(' / ', $lines[0]);
    }

    public function test_sales_invoice_with_zero_vat_and_no_rate_still_gets_language_legal_line(): void
    {
        $invoice = new Invoice([
            'invoice_number' => 'FTE0999',
            'vat' => 0,
            'sum_without_vat' => 100,
            'sum_inc_vat' => 100,
        ]);

        $lt = InvoicePdfTranslator::legalLines(null, InvoiceLanguage::Lithuanian, $invoice);
        $en = InvoicePdfTranslator::legalLines(null, InvoiceLanguage::English, $invoice);

        $this->assertCount(1, $lt);
        $this->assertCount(1, $en);
        $this->assertStringContainsString('49 str.', $lt[0]);
        $this->assertStringContainsString('Directive 2006/112/EC', $en[0]);
    }

    public function test_standard_pvm1_gets_no_legal_lines(): void
    {
        $vatRate = VatRate::query()->create([
            'classificator' => 'PVM1',
            'rate' => 21,
            'description' => 'Pridėtinės vertės mok. 21%',
        ]);

        $invoice = new Invoice([
            'invoice_number' => 'LOCAL-1',
            'vat' => 239.61,
            'sum_without_vat' => 1141,
            'sum_inc_vat' => 1380.61,
        ]);

        $this->assertSame(
            [],
            InvoicePdfTranslator::legalLines($vatRate, InvoiceLanguage::Lithuanian, $invoice),
        );
        $this->assertSame(
            [],
            InvoicePdfTranslator::legalLines($vatRate, InvoiceLanguage::English, $invoice),
        );
    }

    public function test_positive_rate_never_gets_zero_percent_legal_lines_even_if_invoice_vat_is_zero(): void
    {
        $vatRate = VatRate::query()->create([
            'classificator' => 'PVM1',
            'rate' => 21,
            'description' => 'Pridėtinės vertės mok. 21%',
        ]);

        $invoice = new Invoice([
            'invoice_number' => 'FTE-BAD',
            'vat' => 0,
            'sum_without_vat' => 100,
            'sum_inc_vat' => 100,
        ]);

        $this->assertSame(
            [],
            InvoicePdfTranslator::legalLines($vatRate, InvoiceLanguage::English, $invoice),
        );
    }

    public function test_pvm25_reverse_charge_is_language_specific(): void
    {
        $vatRate = VatRate::query()->create([
            'classificator' => 'PVM25',
            'rate' => 0,
            'description' => 'Reverse charge',
        ]);

        $this->assertSame(
            ['Reverse charge — VAT to be accounted for by the recipient.'],
            InvoicePdfTranslator::legalLines($vatRate, InvoiceLanguage::English),
        );
        $this->assertSame(
            ['PVM įstatymo 96 str. 7 d. (atvirkštinis apmokestinimas).'],
            InvoicePdfTranslator::legalLines($vatRate, InvoiceLanguage::Lithuanian),
        );
    }
}
