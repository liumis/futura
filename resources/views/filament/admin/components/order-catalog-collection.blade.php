@php
    /** @var list<array<string, mixed>> $rows */
    $rows = $rows ?? [];
    $sectionKey = (string) ($sectionKey ?? '');
    $heading = (string) ($heading ?? '');
    $productIds = array_values(array_map('intval', $productIds ?? []));
    $initiallyVisible = (bool) ($initiallyVisible ?? false);
@endphp

<div
    class="fi-cargo-order-collection{{ $initiallyVisible ? '' : ' is-filtered-out' }}"
    data-collection-key="{{ $sectionKey }}"
    data-fi-order-section="1"
    data-fi-order-product-ids="{{ e(json_encode($productIds)) }}"
>
    {!! \App\Filament\Admin\Support\ProductCatalogPicker::collectionHeadingHtml($heading) !!}

    @foreach ($rows as $row)
        <div
            class="fi-cargo-order-row fi-sc{{ ! empty($row['is_low_stock']) ? ' fi-cargo-order-row--low-stock' : '' }}{{ ((int) ($row['amount'] ?? 0)) > 0 ? ' fi-cargo-order-row--ordered' : '' }}{{ ((int) ($row['max'] ?? 0)) <= 0 ? ' fi-cargo-order-row--unavailable' : '' }}"
            data-search="{{ e((string) ($row['search'] ?? '')) }}"
            data-stock-meters="{{ e((string) ($row['stock_meters'] ?? '0')) }}"
            data-recommended-meters="{{ e((string) ($row['recommended'] ?? '0')) }}"
            data-color-id="{{ e((string) ($row['color_id'] ?? '0')) }}"
            data-order-cart-label="{{ e((string) ($row['cart_label'] ?? '')) }}"
            data-order-cart-code="{{ e((string) ($row['cart_code'] ?? '')) }}"
            data-order-stock="{{ (int) ($row['stock'] ?? 0) }}"
            data-order-upcoming="{{ (int) ($row['upcoming'] ?? 0) }}"
            data-order-est="{{ (string) ($row['estimated_arrival'] ?? '') }}"
            @if (filled($row['unavailable_title'] ?? null))
                data-unavailable-title="{{ $row['unavailable_title'] }}"
                aria-label="{{ $row['unavailable_title'] }}"
            @endif
        >
            {!! $row['thumb_html'] !!}
            <div class="fi-cargo-order-identity">
                {!! $row['name_html'] !!}
                {!! $row['code_html'] !!}
            </div>
            {!! $row['stock_html'] !!}
            {!! $row['upcoming_html'] !!}
            <div class="fi-cargo-order-footer">
                <div class="fi-cargo-order-amount">
                    <div class="fi-cargo-order-amount-stepper">
                        <button
                            type="button"
                            class="fi-cargo-order-amount-step"
                            data-order-amount-step="-1"
                            aria-label="Decrease amount"
                            @disabled(((int) ($row['amount'] ?? 0)) <= 0)
                        >−</button>
                        <input
                            type="number"
                            class="fi-cargo-order-amount-input"
                            data-order-amount-input="{{ (int) $row['product_id'] }}"
                            inputmode="numeric"
                            min="0"
                            step="1"
                            max="{{ (int) ($row['max'] ?? 0) }}"
                            value="{{ (int) ($row['amount'] ?? 0) }}"
                            aria-label="Amount"
                            @disabled(((int) ($row['max'] ?? 0)) <= 0)
                        />
                        <button
                            type="button"
                            class="fi-cargo-order-amount-step"
                            data-order-amount-step="1"
                            aria-label="Increase amount"
                            @disabled(((int) ($row['max'] ?? 0)) <= 0 || ((int) ($row['amount'] ?? 0)) >= (int) ($row['max'] ?? 0))
                        >+</button>
                    </div>
                </div>
            </div>
        </div>
    @endforeach
</div>
