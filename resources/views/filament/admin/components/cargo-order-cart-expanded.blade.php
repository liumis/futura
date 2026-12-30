@php
    use App\Support\CustomerVisibleStock;

    $customerStock = (bool) ($customerStock ?? false);
    $canAddLine = (bool) ($canAddLine ?? false);
    $addLineField = (bool) ($addLineField ?? false);
    $formatMeters = static function (float $meters): string {
        return rtrim(rtrim(number_format($meters, 2, '.', ''), '0'), '.');
    };
@endphp

@once
    <style>
        .fi-cargo-cart-expanded__check { width: 2rem; text-align: center; }
        .fi-cargo-cart-expanded__likutis { white-space: nowrap; }
        .fi-cargo-cart-expanded__limit { color: #8E9095; font-weight: 500; }
        .fi-cargo-cart-expanded__qty-input {
            width: 4.5rem;
            border: 1px solid #D5D6D2;
            background: #fff;
            padding: 3px 6px;
            text-align: right;
            font: inherit;
        }
    </style>
@endonce

<div class="fi-cargo-cart-expanded">
    <div class="fi-cargo-cart-expanded__hint">
        @if ($customerStock)
            CODE · DESCRIPTION · STOCK · ARRIVING · QTY
        @else
            CODE · DESCRIPTION · LIKUTIS M · ARRIVING M · QTY (M)
        @endif
    </div>

    @if ($items === [])
        <div class="fi-cargo-cart-expanded__empty">
            @if ($customerStock)
                Cart is empty. Set quantities in the product list.
            @elseif ($canAddLine && $addLineField)
                Cart is empty. Search below, use Quick order, or set quantities in the product list.
            @elseif ($canAddLine)
                Cart is empty. Use <strong>+</strong>, Auto order, Quick order, or set quantities in the product list.
            @else
                Cart is empty. Use Quick order or set quantities in the product list.
            @endif
        </div>
    @else
        <div class="fi-cargo-cart-expanded__table-wrap">
            <table class="fi-cargo-cart-expanded__table">
                <thead>
                    <tr>
                        <th class="fi-cargo-cart-expanded__check"><span class="sr-only">Include</span></th>
                        <th>CODE</th>
                        <th>DESCRIPTION</th>
                        <th class="is-num">{{ $customerStock ? 'STOCK' : 'LIKUTIS M' }}</th>
                        <th class="is-num">{{ $customerStock ? 'ARRIVING' : 'ARRIVING M' }}</th>
                        <th class="is-num">{{ $customerStock ? 'QTY' : 'QTY (M)' }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($items as $item)
                        @php
                            $stockDisplay = (float) ($item['color_stock_meters'] ?? $item['stock_meters']);
                            $stockItemsLabel = CustomerVisibleStock::itemsLabel((int) ($item['stock'] ?? 0));
                            $recommended = $customerStock ? 0 : (int) ($item['recommended_meters'] ?? 0);
                            $amountRolls = (int) ($item['amount'] ?? 0);
                            $sizeMeters = (float) ($item['size_meters'] ?? 0);
                            $qtyMeters = $sizeMeters > 0 ? $amountRolls * $sizeMeters : $amountRolls;
                            $arrivingRolls = (int) ($item['on_order_rolls'] ?? 0);
                            $arrivingItemsLabel = CustomerVisibleStock::itemsLabel($arrivingRolls);
                            $productId = (int) $item['product_id'];
                            $included = (bool) ($item['included'] ?? true);
                            $monthsLabel = filled($item['months_label'] ?? null) ? ' · '.$item['months_label'] : '';
                            $forecastTooltip = trim((string) ($item['tooltip'] ?? ''));
                        @endphp
                        <tr wire:key="expanded-cart-{{ $productId }}-{{ $amountRolls }}">
                            <td class="fi-cargo-cart-expanded__check">
                                <input
                                    type="checkbox"
                                    @checked($included)
                                    wire:click.prevent="toggleExpandedCartItem({{ $productId }})"
                                    title="Include in this factory order"
                                >
                            </td>
                            <td class="fi-cargo-cart-expanded__code" @if ($forecastTooltip !== '') title="{{ $forecastTooltip }}" @endif>{{ $item['code'] }}</td>
                            <td class="fi-cargo-cart-expanded__description">{{ $item['description'] ?: $item['label'] }}</td>
                            <td class="is-num fi-cargo-cart-expanded__likutis {{ ! $customerStock && ! empty($item['is_low_stock']) ? 'is-low-stock' : '' }}" @if ($forecastTooltip !== '') title="{{ $forecastTooltip }}" @endif>
                                <span class="fi-cargo-cart-expanded__stock-value">{{ $customerStock ? $stockItemsLabel : $formatMeters($stockDisplay) }}</span>
                                @if ($recommended > 0)
                                    <span class="fi-cargo-cart-expanded__limit"> / {{ $recommended }}</span>
                                @endif
                                @if ($monthsLabel !== '')
                                    <span class="fi-cargo-cart-expanded__limit">{{ $monthsLabel }}</span>
                                @endif
                            </td>
                            <td class="is-num fi-cargo-cart-expanded__on-order">
                                @if ($customerStock)
                                    @if ($arrivingRolls > 0)
                                        <span class="fi-cargo-cart-expanded__on-order-value">{{ $arrivingItemsLabel }}</span>
                                        <span class="fi-cargo-cart-expanded__on-order-label">arriving</span>
                                    @else
                                        <span class="fi-cargo-cart-expanded__on-order-empty">0</span>
                                    @endif
                                @elseif ((float) ($item['on_order_meters'] ?? 0) > 0)
                                    <span class="fi-cargo-cart-expanded__on-order-value">
                                        {{ $formatMeters((float) $item['on_order_meters']) }}
                                    </span>
                                    <span class="fi-cargo-cart-expanded__on-order-label">arriving</span>
                                @else
                                    <span class="fi-cargo-cart-expanded__on-order-empty">0</span>
                                @endif
                            </td>
                            <td class="is-num">
                                <input
                                    type="number"
                                    min="0"
                                    step="1"
                                    @if ($customerStock) max="{{ (int) ($item['max'] ?? 0) }}" @endif
                                    class="fi-cargo-cart-expanded__qty-input"
                                    value="{{ $customerStock ? $amountRolls : $formatMeters($qtyMeters) }}"
                                    wire:change="{{ $customerStock ? 'updateExpandedCartAmount' : 'updateExpandedCartMeters' }}({{ $productId }}, $event.target.value)"
                                >
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($canAddLine)
        <div
            class="fi-cargo-cart-expanded__add{{ $addLineField ? ' fi-cargo-cart-expanded__add--field' : '' }}"
            x-data="{
                open: {{ $addLineField ? 'true' : 'false' }},
                query: '',
                results: [],
                loading: false,
                async search() {
                    this.loading = true;
                    this.results = await $wire.searchExpandedCartProducts(this.query);
                    this.loading = false;
                },
                async choose(id) {
                    await $wire.addExpandedCartProductFromSearch(id);
                    this.query = '';
                    this.results = [];
                    this.open = {{ $addLineField ? 'true' : 'false' }};
                },
            }"
        >
            @unless ($addLineField)
                <button
                    type="button"
                    class="fi-cargo-cart-expanded__add-btn"
                    aria-label="Add product"
                    title="Add product"
                    @click="open = true; $nextTick(() => { $refs.search.focus(); search(); })"
                >+</button>
            @endunless
            <div
                class="fi-cargo-cart-expanded__add-search"
                @unless ($addLineField)
                    x-show="open" x-cloak @click.outside="open = false"
                @endunless
            >
                <input
                    type="search"
                    x-ref="search"
                    x-model="query"
                    placeholder="{{ $addLineField ? 'Add product' : 'Search code, color, collection…' }}"
                    autocomplete="off"
                    @if ($addLineField)
                        @focus="query !== '' && search()"
                        @input.debounce.200ms="query === '' ? results = [] : search()"
                    @else
                        @focus="search()"
                        @input.debounce.200ms="search()"
                    @endif
                    @keydown.escape.prevent="results = []; query = ''"
                >
                <div class="fi-cargo-cart-expanded__add-results" x-show="results.length > 0 && {{ $addLineField ? "query !== ''" : 'true' }}">
                    <template x-for="result in results" :key="result.id">
                        <button type="button" class="fi-cargo-cart-expanded__add-option" @click="choose(result.id)" x-text="result.label"></button>
                    </template>
                </div>
                <div class="fi-cargo-cart-expanded__add-empty" x-show="! loading && query !== '' && results.length === 0">No products found.</div>
            </div>
        </div>
    @endif
</div>
