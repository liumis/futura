@php
    use App\Filament\Admin\Resources\Orders\OrderResource;

    /** @var \App\Models\Invoice $invoice */
    $number = $invoice->displayNumber();
    $pdfUrl = $invoice->primarySharepointUrl();
    $orderUrl = filled($invoice->order_id)
        ? OrderResource::getUrl('edit', ['record' => $invoice->order_id])
        : null;
@endphp

<div
    class="bs-invoice-link bs-invoice-link--static"
    title="{{ $invoice->sharepoint_path ?: $number }}"
>
    <button
        type="button"
        wire:click="mountAction('invoiceQuickView', { invoiceId: {{ $invoice->getKey() }} })"
        class="bs-invoice-link__number"
        title="Quick view {{ $number }}"
    >
        {{ $number }}
    </button>
    @if (filled($pdfUrl) || filled($orderUrl))
        <span class="bs-invoice-link__sep" aria-hidden="true">·</span>
    @endif
    @if (filled($pdfUrl))
        <a
            href="{{ $pdfUrl }}"
            target="_blank"
            rel="noopener noreferrer"
            class="bs-invoice-link__icon-btn"
            title="Open invoice PDF on SharePoint"
        >
            <x-heroicon-o-document-text class="h-3.5 w-3.5" />
            <span class="sr-only">Open on SharePoint</span>
        </a>
    @endif
    @if (filled($orderUrl))
        <a
            href="{{ $orderUrl }}"
            target="_blank"
            rel="noopener noreferrer"
            class="bs-invoice-link__icon-btn"
            title="Open order"
        >
            <x-heroicon-o-shopping-bag class="h-3.5 w-3.5" />
            <span class="sr-only">Open order</span>
        </a>
    @endif
</div>
