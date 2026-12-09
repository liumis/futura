<?php

namespace App\Services;

use App\Enums\InvoiceLanguage;
use App\Models\CompanySetting;
use App\Models\Contact;
use App\Models\Currency;
use App\Models\Invoice;
use App\Models\InvoiceSeries;
use App\Models\User;
use App\Models\VatRate;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ManualSalesInvoiceCreator
{
    /**
     * @param  list<array{description?: mixed, quantity?: mixed, unit_price?: mixed, line_total?: mixed}>  $lines
     * @param  array{
     *     invoice_date?: mixed,
     *     income_type_id?: mixed,
     *     currency?: mixed,
     *     payment_term?: mixed,
     *     paid_amount?: mixed,
     *     paid?: mixed,
     *     comment?: mixed,
     *     invoice_language?: mixed,
     *     vat_rate_id?: mixed
     * }  $options
     */
    public static function create(User $customer, array $lines, array $options = []): Invoice
    {
        $normalizedLines = self::normalizeLines($lines);
        if ($normalizedLines === []) {
            throw new RuntimeException('Add at least one invoice line.');
        }

        $series = InvoiceSeries::default();
        if ($series === null) {
            throw new RuntimeException('No default invoice series configured. Add one under Financial options → Invoices series and mark it as default.');
        }

        $net = round(array_sum(array_column($normalizedLines, 'line_total')), 2);
        if ($net <= 0) {
            throw new RuntimeException('Invoice total must be greater than zero.');
        }

        $vatRate = null;
        if (filled($options['vat_rate_id'] ?? null)) {
            $vatRate = VatRate::query()->find((int) $options['vat_rate_id']);
        }
        $vatRate ??= VatRateResolver::forUser($customer);
        [$sumWithoutVat, $vat, $sumIncVat] = VatRateResolver::calculateFromNet($net, $vatRate);

        $incomeTypeId = filled($options['income_type_id'] ?? null)
            ? (int) $options['income_type_id']
            : (Invoice::servicesIncomeTypeId() ?? Invoice::goodsIncomeTypeId());

        $currency = Currency::normalize(
            is_string($options['currency'] ?? null) ? (string) $options['currency'] : Currency::defaultCode()
        );
        $paymentTerm = array_key_exists('payment_term', $options)
            ? (filled($options['payment_term']) ? (int) $options['payment_term'] : null)
            : Invoice::paymentTermFromCustomer($customer);

        $paidAmount = round((float) ($options['paid_amount'] ?? 0), 2);
        $paid = (bool) ($options['paid'] ?? false);
        if ($paid) {
            $paidAmount = round((float) $sumIncVat, 2);
        } elseif (Invoice::amountsAreFullyPaid($paidAmount, (float) $sumIncVat)) {
            $paid = true;
        }

        $invoiceDate = filled($options['invoice_date'] ?? null)
            ? (string) $options['invoice_date']
            : now()->toDateString();

        $language = InvoiceLanguage::normalize(
            is_string($options['invoice_language'] ?? null)
                ? (string) $options['invoice_language']
                : $customer->invoice_language
        );

        return DB::transaction(function () use (
            $customer,
            $normalizedLines,
            $series,
            $sumWithoutVat,
            $vat,
            $sumIncVat,
            $vatRate,
            $incomeTypeId,
            $currency,
            $paymentTerm,
            $paidAmount,
            $paid,
            $invoiceDate,
            $options,
            $language,
        ): Invoice {
            $contact = Contact::syncFromCustomer($customer);
            $seriesNumber = $series->nextSeriesNumber();
            $invoiceNumber = $series->formatNumber($seriesNumber);

            $invoice = Invoice::query()->create([
                'order_id' => null,
                'invoice_series_id' => $series->id,
                'series_number' => $seriesNumber,
                'invoice_number' => $invoiceNumber,
                'contact_id' => $contact->id,
                'invoice_date' => $invoiceDate,
                'sum_without_vat' => $sumWithoutVat,
                'vat' => $vat,
                'sum_inc_vat' => $sumIncVat,
                'vat_rate_id' => $vatRate?->id,
                'currency' => $currency,
                'payment_term' => $paymentTerm,
                'paid_amount' => $paidAmount,
                'paid' => $paid,
                'income_type_id' => $incomeTypeId,
                'expense_type_id' => null,
                'is_own_account' => false,
                'sales_lines' => $normalizedLines,
                'comment' => filled($options['comment'] ?? null) ? trim((string) $options['comment']) : null,
                'upload_date' => now()->toDateString(),
                'uploaded_by' => auth()->id(),
                'pdf_path' => null,
                'file_name' => $invoiceNumber.'.pdf',
                'file_mime' => 'application/pdf',
                'file_content' => null,
            ]);

            InvoiceDefaultFinanceLines::apply($invoice);

            return InvoicePdfGenerator::generateBothLanguagesOnSharepoint(
                $invoice,
                CompanySetting::instance(),
                $language,
            );
        });
    }

    /**
     * @param  list<array{description?: mixed, quantity?: mixed, unit_price?: mixed, line_total?: mixed}>  $lines
     * @return list<array{description: string, quantity: float, unit_price: float, line_total: float}>
     */
    public static function normalizeLines(array $lines): array
    {
        $out = [];

        foreach ($lines as $row) {
            if (! is_array($row)) {
                continue;
            }

            $description = trim((string) ($row['description'] ?? ''));
            if ($description === '') {
                continue;
            }

            $quantity = round((float) ($row['quantity'] ?? 1), 3);
            if ($quantity == 0.0) {
                continue;
            }

            $unitPrice = round((float) ($row['unit_price'] ?? 0), 2);
            $lineTotal = array_key_exists('line_total', $row) && filled($row['line_total'])
                ? round((float) $row['line_total'], 2)
                : round($quantity * $unitPrice, 2);

            if ($lineTotal == 0.0 && $unitPrice == 0.0) {
                continue;
            }

            $out[] = [
                'description' => $description,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];
        }

        return $out;
    }
}
