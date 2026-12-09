@php
    use App\Filament\Admin\Pages\Invoices;
    use App\Support\Money;

    /** @var \App\Models\Invoice $invoice */
    $data = \App\Services\InvoicePdfGenerator::buildInvoiceData($invoice);
    $currency = $invoice->currencyCode();
    $ltFileUrl = $invoice->canOpenLanguagePdf() ? $invoice->displayFileUrl('lt') : null;
    $enFileUrl = $invoice->canOpenLanguagePdf() ? $invoice->displayFileUrl('en') : null;
    $fileUrl = $invoice->displayFileUrl();
    $editUrl = Invoices::getUrl([
        'edit_invoice' => $invoice->getKey(),
        'filters' => [
            'month' => 'any',
            'invoice_number' => filled($invoice->invoice_number)
                ? (string) $invoice->invoice_number
                : (string) $invoice->getKey(),
        ],
    ]);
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
        <div class="flex shrink-0 flex-wrap items-center gap-2">
            @if (filled($ltFileUrl) && filled($enFileUrl))
                <a
                    href="{{ $ltFileUrl }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-2.5 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-primary-500"
                >LT</a>
                <a
                    href="{{ $enFileUrl }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-2.5 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-primary-500"
                >EN</a>
            @elseif (filled($fileUrl))
                <a
                    href="{{ $fileUrl }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="inline-flex items-center gap-1.5 rounded-lg bg-primary-600 px-2.5 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-primary-500 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
                >
                    <x-heroicon-m-arrow-top-right-on-square class="h-3.5 w-3.5" />
                    Open file
                </a>
            @endif
            <a
                href="{{ $editUrl }}"
                target="_blank"
                rel="noopener noreferrer"
                class="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-2.5 py-1.5 text-xs font-medium text-gray-700 shadow-sm transition hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
            >
                <x-heroicon-m-folder-open class="h-3.5 w-3.5" />
                Open in Invoices
            </a>
        </div>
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
