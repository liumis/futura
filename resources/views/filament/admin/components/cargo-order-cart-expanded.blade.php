@php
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
        CODE · DESCRIPTION · LIKUTIS M · PLAUKIA M · QTY (M) · NOTES. Double-click Notes to edit.
    </div>

    @if ($items === [])
        <div class="fi-cargo-cart-expanded__empty">
            Cart is empty. Use <strong>Add line</strong>, Auto order, Quick order, or set quantities in the product list.
        </div>
    @else
        <div class="fi-cargo-cart-expanded__table-wrap">
            <table class="fi-cargo-cart-expanded__table">
                <thead>
                    <tr>
                        <th class="fi-cargo-cart-expanded__check"><span class="sr-only">Include</span></th>
                        <th>CODE</th>
                        <th>DESCRIPTION</th>
                        <th class="is-num">LIKUTIS M</th>
                        <th class="is-num">PLAUKIA M</th>
                        <th class="is-num">QTY (M)</th>
                        <th>NOTES</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($items as $item)
                        @php
                            $stockDisplay = (float) ($item['color_stock_meters'] ?? $item['stock_meters']);
                            $recommended = (int) ($item['recommended_meters'] ?? 0);
                            $amountRolls = (int) ($item['amount'] ?? 0);
                            $sizeMeters = (float) ($item['size_meters'] ?? 0);
                            $qtyMeters = $sizeMeters > 0 ? $amountRolls * $sizeMeters : $amountRolls;
                            $note = (string) ($item['note'] ?? '');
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
                            <td class="is-num fi-cargo-cart-expanded__likutis {{ ! empty($item['is_low_stock']) ? 'is-low-stock' : '' }}" @if ($forecastTooltip !== '') title="{{ $forecastTooltip }}" @endif>
                                <span class="fi-cargo-cart-expanded__stock-value">{{ $formatMeters($stockDisplay) }}</span>
                                @if ($recommended > 0)
                                    <span class="fi-cargo-cart-expanded__limit"> / {{ $recommended }}</span>
                                @endif
                                @if ($monthsLabel !== '')
                                    <span class="fi-cargo-cart-expanded__limit">{{ $monthsLabel }}</span>
                                @endif
                            </td>
                            <td class="is-num fi-cargo-cart-expanded__on-order">
                                @if ((float) ($item['on_order_meters'] ?? 0) > 0)
                                    <span class="fi-cargo-cart-expanded__on-order-value">
                                        {{ $formatMeters((float) $item['on_order_meters']) }}
                                    </span>
                                    <span class="fi-cargo-cart-expanded__on-order-label">plaukia</span>
                                @else
                                    <span class="fi-cargo-cart-expanded__on-order-empty">0</span>
                                @endif
                            </td>
                            <td class="is-num">
                                <input
                                    type="number"
                                    min="0"
                                    step="1"
                                    class="fi-cargo-cart-expanded__qty-input"
                                    value="{{ $formatMeters($qtyMeters) }}"
                                    wire:change="updateExpandedCartMeters({{ $productId }}, $event.target.value)"
                                >
                            </td>
                            <td
                                class="ss-cell-edit fi-cargo-cart-expanded__editable"
                                title="Double-click to edit"
                                x-data="{
                                    editing: false,
                                    value: {{ \Illuminate\Support\Js::from($note) }},
                                    start() {
                                        this.editing = true;
                                        this.$nextTick(() => {
                                            this.$refs.input?.focus();
                                            this.$refs.input?.select();
                                        });
                                    },
                                    commit() {
                                        if (! this.editing) {
                                            return;
                                        }
                                        this.editing = false;
                                        const next = String(this.value ?? '').trim();
                                        this.value = next;
                                        $wire.updateExpandedCartNote({{ $productId }}, next);
                                    },
                                    cancel() {
                                        this.editing = false;
                                        this.value = {{ \Illuminate\Support\Js::from($note) }};
                                    }
                                }"
                                @dblclick="if (! editing) start()"
                            >
                                <span
                                    class="fi-cargo-cart-expanded__value"
                                    x-show="! editing"
                                    x-text="value || '—'"
                                    :class="{ 'fi-cargo-cart-expanded__placeholder': ! value }"
                                ></span>
                                <input
                                    type="text"
                                    class="fi-cargo-cart-expanded__note"
                                    placeholder="Notes"
                                    x-show="editing"
                                    x-cloak
                                    x-ref="input"
                                    x-model="value"
                                    @keydown.enter.prevent="commit()"
                                    @keydown.escape.prevent="cancel()"
                                    @blur="commit()"
                                >
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <p class="fi-cargo-cart-expanded__add-hint">
        Use <strong>Add line</strong> below to pick a product for this supplier.
    </p>
</div>
