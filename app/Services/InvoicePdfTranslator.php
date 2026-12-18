<?php

namespace App\Services;

use App\Enums\InvoiceLanguage;
use App\Models\DocumentTemplate;
use App\Models\Invoice;
use App\Models\VatRate;

class InvoicePdfTranslator
{
    /**
     * @return array<string, string>
     */
    public static function strings(InvoiceLanguage $language): array
    {
        [$lt, $en] = DocumentTemplate::languageDictionaries(DocumentTemplate::KEY_SALES_INVOICE, [
            'invoice_title' => 'PVM sąskaita faktūra',
            'invoice_no' => 'Serija ir numeris:',
            'invoice_date' => 'Išrašymo data:',
            'order_no' => 'Užsakymo Nr.:',
            'customer_order_no' => 'Kliento užsakymo Nr.:',
            'tracking' => 'Sekimo Nr.:',
            'packing_slip_code' => 'Važtaraščio/pakavimo lapo kodas:',
            'from' => 'Pardavėjas',
            'bill_to' => 'Pirkėjas',
            'company_id' => 'Juridinio asmens kodas:',
            'vat' => 'PVM mokėtojo kodas:',
            'iban' => 'IBAN:',
            'bic' => 'BIC:',
            'collection' => 'Kolekcija',
            'color' => 'Spalva',
            'product_code' => 'Prekės kodas',
            'size_m' => 'Ilgis (m)',
            'qty' => 'Kiekis',
            'unit_price' => 'Vieneto kaina be PVM',
            'line_total' => 'Apmokestinamoji vertė',
            'no_line_items' => 'Nėra eilučių',
            'pvm_vat' => 'PVM',
            'vat_rate_applied' => 'Taikomas PVM tarifas:',
            'thank_you' => 'Dėkojame už bendradarbiavimą.',
            'subtotal' => 'Tarpinė suma',
            'shipping' => 'Pristatymas',
            'amount_excl_vat' => 'Suma be PVM',
            'vat_amount' => 'PVM',
            'total_due' => 'Mokėtina suma',
            'footer_generated' => 'Sugeneruota',
            'roll_unit' => 'rit.',
            'netto' => 'Netto',
            'brutto' => 'Brutto',
            'packing' => 'Pakavimas',
            'plastic' => 'plastikas',
            'carton_i' => 'kartonas I',
            'carton_ii' => 'kartonas II',
        ], [
            'invoice_title' => 'VAT invoice',
            'invoice_no' => 'Series and number:',
            'invoice_date' => 'Date of issue:',
            'order_no' => 'Order no:',
            'customer_order_no' => 'Your order / PO:',
            'tracking' => 'Tracking:',
            'packing_slip_code' => 'Waybill / packing slip code:',
            'from' => 'Seller',
            'bill_to' => 'Buyer',
            'company_id' => 'Company registration number:',
            'vat' => 'VAT identification number:',
            'iban' => 'IBAN:',
            'bic' => 'BIC:',
            'collection' => 'Collection',
            'color' => 'Color',
            'product_code' => 'Product code',
            'size_m' => 'Size (m)',
            'qty' => 'Quantity',
            'unit_price' => 'Unit price exclusive of VAT',
            'line_total' => 'Taxable amount',
            'no_line_items' => 'No line items',
            'pvm_vat' => 'VAT',
            'vat_rate_applied' => 'VAT rate applied:',
            'thank_you' => 'Thank you for your business.',
            'subtotal' => 'Subtotal',
            'shipping' => 'Shipping',
            'amount_excl_vat' => 'Amount excl. VAT',
            'vat_amount' => 'VAT',
            'total_due' => 'Total payable',
            'footer_generated' => 'Generated',
            'roll_unit' => 'roll.',
            'netto' => 'Netto',
            'brutto' => 'Brutto',
            'packing' => 'Packing',
            'plastic' => 'plastic',
            'carton_i' => 'cardboard I',
            'carton_ii' => 'cardboard II',
        ]);

        return $language === InvoiceLanguage::Lithuanian ? $lt : $en;
    }

    /**
     * Single sales PDF labels in "Lithuanian / English" form.
     *
     * @return array<string, string>
     */
    public static function bilingualStrings(): array
    {
        $lt = self::strings(InvoiceLanguage::Lithuanian);
        $en = self::strings(InvoiceLanguage::English);
        $out = [];

        foreach ($lt as $key => $ltValue) {
            $enValue = $en[$key] ?? $ltValue;
            $out[$key] = $ltValue === $enValue
                ? $ltValue
                : $ltValue.' / '.$enValue;
        }

        return $out;
    }

    /**
     * Legal notices for the invoice PDF — language-specific (LT PDF → LT text, EN → EN).
     * 0% / reverse-charge lines only; standard 21% (PVM1) gets no legal sentence.
     *
     * @return list<string>
     */
    public static function legalLines(?VatRate $vatRate, InvoiceLanguage $language, ?Invoice $invoice = null): array
    {
        $classificator = $vatRate !== null ? (string) $vatRate->classificator : '';

        if ($classificator === 'PVM25') {
            return [
                DocumentTemplate::text(
                    DocumentTemplate::KEY_SALES_INVOICE,
                    $language === InvoiceLanguage::Lithuanian ? 'legal_reverse_charge_lt' : 'legal_reverse_charge_en',
                    [],
                    $language === InvoiceLanguage::Lithuanian
                        ? 'PVM įstatymo 96 str. 7 d. (atvirkštinis apmokestinimas).'
                        : 'Reverse charge — VAT to be accounted for by the recipient.',
                ),
            ];
        }

        if ($classificator === 'NEOBJ.' && filled($vatRate?->description)) {
            return [(string) $vatRate->description];
        }

        if (self::shouldAttachZeroRateLegalLines($vatRate, $invoice)) {
            return [
                DocumentTemplate::text(
                    DocumentTemplate::KEY_SALES_INVOICE,
                    $language === InvoiceLanguage::Lithuanian ? 'legal_zero_rate_lt' : 'legal_zero_rate_en',
                    [],
                    $language === InvoiceLanguage::Lithuanian
                        ? 'PVM įstatymo 49 str. 1 dalį arba ES Direktyvos 2006/112/EB 138 (1) straipsnis 0% tarifas.'
                        : 'Directive 2006/112/EC Article 138 (1) VAT 0% (reverse charge)',
                ),
            ];
        }

        return [];
    }

    /**
     * Bilingual legal notices for the single LT/EN sales PDF.
     *
     * @return list<string>
     */
    public static function bilingualLegalLines(?VatRate $vatRate, ?Invoice $invoice = null): array
    {
        $lt = self::legalLines($vatRate, InvoiceLanguage::Lithuanian, $invoice);
        $en = self::legalLines($vatRate, InvoiceLanguage::English, $invoice);

        if ($lt === [] && $en === []) {
            return [];
        }

        $lines = [];
        $count = max(count($lt), count($en));

        for ($i = 0; $i < $count; $i++) {
            $ltLine = $lt[$i] ?? null;
            $enLine = $en[$i] ?? null;

            if (filled($ltLine) && filled($enLine) && $ltLine !== $enLine) {
                $lines[] = $ltLine.' / '.$enLine;

                continue;
            }

            $lines[] = (string) ($ltLine ?? $enLine);
        }

        return $lines;
    }

    private static function shouldAttachZeroRateLegalLines(?VatRate $vatRate, ?Invoice $invoice): bool
    {
        if ($vatRate !== null) {
            $rate = VatRateResolver::numericRate($vatRate);

            // Standard / positive VAT (e.g. PVM1 21%) — never attach 0% legal notice.
            if ($rate > 0) {
                return false;
            }

            $classificator = (string) $vatRate->classificator;

            return in_array($classificator, ['PVM13', 'PVM12', 'PVM14', 'PVM15', 'PVM100', 'PVM48', 'PVM41', 'PVM4'], true)
                || $rate <= 0.0;
        }

        if ($invoice === null) {
            return false;
        }

        // No vat_rate row: only when invoice VAT amount is actually ~0.
        if (abs((float) ($invoice->vat ?? 0)) >= 0.005) {
            return false;
        }

        return $invoice->looksLikeSalesInvoice() || $invoice->isExportSale();
    }
}
