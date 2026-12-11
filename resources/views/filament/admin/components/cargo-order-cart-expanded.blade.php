@php
    $formatMeters = static function (float $meters): string {
        return rtrim(rtrim(number_format($meters, 2, '.', ''), '0'), '.');
    };
@endphp

<div class="fi-cargo-cart-expanded">
    <div class="fi-cargo-cart-expanded__hint">
        Stock shows color total vs limit · On order = plaukia (unreceived warehouse orders) · Qty is rolls · Double-click Qty or Notes to edit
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
                        <th>Code</th>
                        <th>Description</th>
                        <th class="is-num">Stock (m)</th>
                        <th class="is-num">On order (m)</th>
                        <th class="is-num">Qty (rolls)</th>
                        <th>Notes</th>
                        <th class="is-actions"><span class="sr-only">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($items as $item)
                        @php
                            $stockDisplay = (float) ($item['color_stock_meters'] ?? $item['stock_meters']);
                            $recommended = (int) ($item['recommended_meters'] ?? 0);
                            $months = $item['months'] ?? null;
                            $stockHint = $recommended > 0
                                ? ' / '.$recommended.($months !== null ? ' · '.$months.' MEN.' : '')
                                : '';
                            $amount = (int) ($item['amount'] ?? 0);
                            $note = (string) ($item['note'] ?? '');
                            $productId = (int) $item['product_id'];
                        @endphp
                        <tr wire:key="expanded-cart-{{ $productId }}-{{ $amount }}">
                            <td class="fi-cargo-cart-expanded__code">{{ $item['code'] }}</td>
                            <td class="fi-cargo-cart-expanded__description">{{ $item['description'] ?: $item['label'] }}</td>
                            <td class="is-num {{ ! empty($item['is_low_stock']) ? 'is-low-stock' : '' }}">
                                <span class="fi-cargo-cart-expanded__stock-value">{{ $formatMeters($stockDisplay) }}</span>
                                @if ($stockHint !== '')
                                    <span class="fi-cargo-cart-expanded__hint-inline" title="Limit / months of cover at current stock + on order">
                                        {{ $stockHint }}
                                    </span>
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
                            <td
                                class="is-num ss-cell-edit fi-cargo-cart-expanded__editable"
                                title="Double-click to edit"
                                x-data="{
                                    editing: false,
                                    value: {{ $amount }},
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
                                        const next = Math.max(0, parseInt(this.value, 10) || 0);
                                        this.value = next;
                                        $wire.updateExpandedCartAmount({{ $productId }}, next);
                                    },
                                    cancel() {
                                        this.editing = false;
                                        this.value = {{ $amount }};
                                    }
                                }"
                                @dblclick="if (! editing) start()"
                            >
                                <span
                                    class="fi-cargo-cart-expanded__value"
                                    x-show="! editing"
                                    x-text="value"
                                ></span>
                                <input
                                    type="number"
                                    min="0"
                                    step="1"
                                    class="fi-cargo-cart-expanded__qty"
                                    x-show="editing"
                                    x-ref="input"
                                    x-model="value"
                                    @keydown.enter.prevent="commit()"
                                    @keydown.escape.prevent="cancel()"
                                    @blur="commit()"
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
                                    x-ref="input"
                                    x-model="value"
                                    @keydown.enter.prevent="commit()"
                                    @keydown.escape.prevent="cancel()"
                                    @blur="commit()"
                                >
                            </td>
                            <td class="is-actions">
                                <button
                                    type="button"
                                    class="fi-cargo-cart-expanded__remove"
                                    wire:click="removeExpandedCartItem({{ $productId }})"
                                    title="Remove"
                                >×</button>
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
