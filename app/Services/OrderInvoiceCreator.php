<?php

namespace App\Services;

use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Models\CompanySetting;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\InvoiceSeries;
use App\Models\Order;

class OrderInvoiceCreator
{
    public static function createFromShippedOrder(Order $order): Invoice
    {
        $existing = Invoice::query()->where('order_id', $order->id)->first();

        if ($existing !== null) {
            return self::syncAmountsAndPdf($existing, $order);
        }

        $order->loadMissing('user');
        OrderResource::recalculateOrderAmount($order->fresh());
        $order = $order->fresh(['user']);

        if ($order->user === null) {
            throw new \RuntimeException('Order has no customer; cannot create a sales invoice.');
        }

        $company = CompanySetting::instance();
        $contact = Contact::syncFromCustomer($order->user);
        $series = InvoiceSeries::default();

        if ($series === null) {
            throw new \RuntimeException('No default invoice series configured. Add one under Financial options → Invoices series and mark it as default.');
        }

        $seriesNumber = $series->nextSeriesNumber();
        $invoiceNumber = $series->formatNumber($seriesNumber);
        $vatRate = VatRateResolver::forUser($order->user);
        [$sumWithoutVat, $vat, $sumIncVat] = VatRateResolver::calculateFromNet((float) $order->amount, $vatRate);

        $tracking = trim((string) ($order->tracking_number ?? ''));

        $invoice = Invoice::query()->create([
            'order_id' => $order->id,
            'invoice_series_id' => $series->id,
            'series_number' => $seriesNumber,
            'invoice_number' => $invoiceNumber,
            'contact_id' => $contact->id,
            'invoice_date' => now()->toDateString(),
            'sum_without_vat' => $sumWithoutVat,
            'vat' => $vat,
            'sum_inc_vat' => $sumIncVat,
            'vat_rate_id' => $vatRate?->id,
            'payment_term' => Invoice::paymentTermFromCustomer($order->user),
            'paid_amount' => 0,
            'paid' => false,
            'packing_slip_code' => $tracking !== '' ? $tracking : null,
            'upload_date' => now()->toDateString(),
            'uploaded_by' => auth()->id(),
            'pdf_path' => null,
            'file_name' => $invoiceNumber.'.pdf',
            'file_mime' => 'application/pdf',
            'file_content' => null,
        ]);

        return InvoicePdfGenerator::storeForInvoice($invoice, $order, $company);
    }

    public static function syncAmountsAndPdf(Invoice $invoice, ?Order $order = null): Invoice
    {
        $invoice->loadMissing(['order.user', 'vatRate']);
        $order ??= $invoice->order;

        if ($order === null) {
            throw new \RuntimeException('Only order sales invoices can be synchronized.');
        }

        OrderResource::recalculateOrderAmount($order->fresh());
        $order = $order->fresh(['user']);

        $vatRate = VatRateResolver::forUser($order->user);
        [$sumWithoutVat, $vat, $sumIncVat] = VatRateResolver::calculateFromNet((float) $order->amount, $vatRate);

        $tracking = trim((string) ($order->tracking_number ?? ''));
        $payload = [
            'sum_without_vat' => $sumWithoutVat,
            'vat' => $vat,
            'sum_inc_vat' => $sumIncVat,
            'vat_rate_id' => $vatRate?->id ?? $invoice->vat_rate_id,
        ];

        if (! $invoice->hasPackingSlipCode() && $tracking !== '') {
            $payload['packing_slip_code'] = $tracking;
        }

        $invoice->update($payload);

        return InvoicePdfGenerator::storeForInvoice($invoice->fresh(), $order);
    }

    /**
     * Recalculate amounts and regenerate SharePoint LT/EN PDFs for every invoice linked to the order.
     *
     * @return list<Invoice>
     */
    public static function syncExistingForOrder(Order $order): array
    {
        $synced = [];

        foreach ($order->invoiceCollection() as $invoice) {
            if (! $invoice instanceof Invoice) {
                continue;
            }

            $synced[] = self::syncAmountsAndPdf($invoice, $order);
        }

        return $synced;
    }
}
