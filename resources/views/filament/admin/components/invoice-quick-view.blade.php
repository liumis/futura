@php
    use App\Support\Money;

    /** @var \App\Models\Invoice $invoice */
    $data = \App\Services\InvoicePdfGenerator::buildInvoiceData($invoice);
    $currency = $invoice->currencyCode();
    $pdfUrl = $invoice->primarySharepointUrl()
        ?? $invoice->languagePdfUrl('lt')
        ?? $invoice->languagePdfUrl('en');
    $pvmLabel = \App\Services\PvmReportBuilder::rateLabel($invoice->vatRate);
@endphp

<div class="space-y-4 text-sm text-gray-700 dark:text-gray-200">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex flex-wrap gap-2 text-xs text-gray-500 dark:text-gray-400">
            @if (filled($pvmLabel))
                <span class="rounded-md bg-gray-100 px-2 py-1 font-medium dark:bg-gray-800">{{ $pvmLabel }}</span>
            @endif
            @if ($invoice->isDraft())
                <span class="rounded-md bg-amber-50 px-2 py-1 font-medium text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">Draft / review</span>
            @endif
        </div>
        @if (filled($pdfUrl))
            <a
                href="{{ $pdfUrl }}"
                target="_blank"
                rel="noopener"
                class="inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs font-medium text-primary-600 transition hover:bg-gray-100 dark:text-primary-400 dark:hover:bg-gray-800"
            >
                <x-heroicon-o-document-text class="h-4 w-4" />
                Open PDF
            </a>
        @endif
    </div>

    @include('filament.admin.components.invoice-details-header', [
        'issuer' => $data['issuer'],
        'customer' => $data['customer'],
        'invoiceNumber' => $data['invoiceNumber'],
        'invoiceDate' => $data['invoiceDate'],
        'orderNumber' => $data['orderNumber'],
        'lines' => $data['lines'],
        'subtotal' => $data['subtotal'],
        'shipping' => $data['shipping'],
        'sumWithoutVat' => $data['sumWithoutVat'],
        'vat' => $data['vat'],
        'sumIncVat' => $data['sumIncVat'],
        'hasOrderTotals' => $invoice->order_id !== null,
        'currency' => $currency,
    ])

    <div class="grid gap-3 border-t border-gray-200 pt-3 sm:grid-cols-2 lg:grid-cols-4 dark:border-gray-700">
        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Paid</p>
            <p>{{ Money::format((float) $invoice->paid_amount, 2, $currency) }}{{ $invoice->paid ? ' · paid in full' : '' }}</p>
        </div>
        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Payment term</p>
            <p>{{ $invoice->payment_term !== null ? ((int) $invoice->payment_term).' days' : '—' }}</p>
        </div>
        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Category</p>
            <p>
                @if ($invoice->is_own_account)
                    Savo sąskaita
                @elseif ($invoice->incomeType)
                    Income · {{ $invoice->incomeType->name }}
                @elseif ($invoice->expenseType)
                    Expense · {{ $invoice->expenseType->name }}
                @else
                    —
                @endif
            </p>
        </div>
        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Contact</p>
            <p>{{ $invoice->contact?->company_name ?: '—' }}</p>
        </div>
    </div>
</div>
