@php
    use App\Services\FactoryOrderWindow;

    $formatMeters = static function (float $meters): string {
        return rtrim(rtrim(number_format($meters, 2, '.', ''), '0'), '.');
    };

    $editable = (bool) ($editable ?? false);
    $items = is_array($items ?? null) ? $items : FactoryOrderWindow::items($cargo);
    $addableProducts = is_array($addableProducts ?? null) ? $addableProducts : [];
    $totalMeters = collect($items)->sum(fn (array $item): float => (float) ($item['qty_meters'] ?? 0));
    $supplierName = trim((string) ($cargo->supplier?->name ?? ''));
@endphp

@once
    <style>
        .fi-cargo-order-window__supplier {
            margin: 0 0 8px;
            font-size: 13px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }
        .fi-cargo-order-window__meta {
            display: grid;
            gap: 8px 16px;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            margin-bottom: 12px;
            font-size: 12px;
        }
        .fi-cargo-order-window__meta span {
            display: block;
            color: #8E9095;
        }
        .fi-cargo-order-window__qty,
        .fi-cargo-order-window__note {
            width: 100%;
            border: 1px solid #D5D6D2;
            background: #fff;
            padding: 3px 6px;
            font: inherit;
        }
        .fi-cargo-order-window__qty { width: 5.5rem; text-align: right; }
        .fi-cargo-order-window__total {
            margin: 8px 0 0;
            text-align: right;
            font-size: 12px;
            letter-spacing: 0.04em;
        }
        .fi-cargo-order-window__add {
            display: flex;
            gap: 8px;
            align-items: center;
            margin-top: 10px;
        }
        .fi-cargo-order-window__add select { flex: 1; min-width: 0; }
    </style>
@endonce

<div class="fi-cargo-cart-expanded fi-cargo-order-window">
    <div class="fi-cargo-order-window__meta">
        <div><span>Factory order</span>#{{ $cargo->id }}</div>
        <div><span>Status</span>{{ $cargo->status?->getLabel() ?? '—' }}</div>
        <div><span>Order / Invoice no</span>{{ filled($cargo->tracking) ? $cargo->tracking : '—' }}</div>
        <div><span>Tracking</span>{{ filled($cargo->tracking_number) ? $cargo->tracking_number : '—' }}</div>
        <div><span>Order date</span>{{ $cargo->date_shipped?->format('Y-m-d') ?: '—' }}</div>
        <div><span>Estimated arrival</span>{{ $cargo->estimated_arrival?->format('Y-m-d') ?: '—' }}</div>
        <div><span>Actual date</span>{{ $cargo->actual_date?->format('Y-m-d') ?: '—' }}</div>
        <div><span>Lines</span>{{ count($items) }}</div>
    </div>

    @php
        $relatedDocs = $cargo->relatedDocumentsList();
    @endphp
    @if ($relatedDocs !== [])
        <div class="mb-3">
            <p class="mb-1 font-medium text-gray-500 dark:text-gray-400">Related documents</p>
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($relatedDocs as $doc)
                    <li>
                        <a href="{{ $doc['web_url'] }}" target="_blank" rel="noopener" class="text-primary-600 underline">{{ $doc['label'] }}</a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($supplierName !== '')
        <p class="fi-cargo-order-window__supplier">{{ $supplierName }}</p>
    @endif

    @if ($items === [])
        <div class="fi-cargo-cart-expanded__empty">
            No items on this factory order.
        </div>
    @else
        <div class="fi-cargo-cart-expanded__table-wrap">
            <table class="fi-cargo-cart-expanded__table">
                <thead>
                    <tr>
                        @if ($editable)
                            <th class="fi-cargo-cart-expanded__check"><span class="sr-only">Include</span></th>
                        @endif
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
                            $productId = (int) $item['product_id'];
                            $recommended = (int) ($item['recommended_meters'] ?? 0);
                            $monthsLabel = filled($item['months_label'] ?? null) ? ' · '.$item['months_label'] : '';
                            $forecastTooltip = trim((string) ($item['tooltip'] ?? ''));
                            $note = (string) ($item['note'] ?? '');
                        @endphp
                        <tr wire:key="factory-order-window-{{ $cargo->id }}-{{ $productId }}">
                            @if ($editable)
                                <td class="fi-cargo-cart-expanded__check">
                                    <input
                                        type="checkbox"
                                        checked
                                        wire:click.prevent="removeQuickViewLine({{ $productId }})"
                                        title="Remove from this factory order"
                                    >
                                </td>
                            @endif
                            <td class="fi-cargo-cart-expanded__code" @if ($forecastTooltip !== '') title="{{ $forecastTooltip }}" @endif>{{ $item['code'] }}</td>
                            <td class="fi-cargo-cart-expanded__description">{{ $item['description'] }}</td>
                            <td class="is-num fi-cargo-cart-expanded__likutis {{ ! empty($item['is_low_stock']) ? 'is-low-stock' : '' }}" @if ($forecastTooltip !== '') title="{{ $forecastTooltip }}" @endif>
                                <span class="fi-cargo-cart-expanded__stock-value">{{ $formatMeters((float) $item['color_stock_meters']) }}</span>
                                @if ($recommended > 0)
                                    <span class="fi-cargo-cart-expanded__limit"> / {{ $recommended }}</span>
                                @endif
                                @if ($monthsLabel !== '')
                                    <span class="fi-cargo-cart-expanded__limit">{{ $monthsLabel }}</span>
                                @endif
                            </td>
                            <td class="is-num fi-cargo-cart-expanded__on-order">
                                @if ((float) ($item['on_order_meters'] ?? 0) > 0)
                                    <span class="fi-cargo-cart-expanded__on-order-value">{{ $formatMeters((float) $item['on_order_meters']) }}</span>
                                    <span class="fi-cargo-cart-expanded__on-order-label">plaukia</span>
                                @else
                                    <span class="fi-cargo-cart-expanded__on-order-empty">0</span>
                                @endif
                            </td>
                            <td class="is-num">
                                @if ($editable)
                                    <input
                                        type="number"
                                        min="0"
                                        step="1"
                                        class="fi-cargo-order-window__qty"
                                        value="{{ $formatMeters((float) $item['qty_meters']) }}"
                                        wire:change="updateQuickViewMeters({{ $productId }}, $event.target.value)"
                                    >
                                @else
                                    {{ $formatMeters((float) $item['qty_meters']) }}
                                @endif
                            </td>
                            <td>
                                @if ($editable)
                                    <input
                                        type="text"
                                        class="fi-cargo-order-window__note"
                                        value="{{ $note }}"
                                        wire:change="updateQuickViewNote({{ $productId }}, $event.target.value)"
                                    >
                                @else
                                    {{ $note !== '' ? $note : '—' }}
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="fi-cargo-order-window__total">
            VISO {{ count($items) }} POZ. · {{ $formatMeters((float) $totalMeters) }} m
        </p>
    @endif

    @if ($editable)
        <div class="fi-cargo-order-window__add">
            <select wire:model="quickViewAddProductId" class="fi-cargo-order-window__note">
                <option value="">Add line</option>
                @foreach ($addableProducts as $productId => $label)
                    <option value="{{ $productId }}">{{ $label }}</option>
                @endforeach
            </select>
            <button type="button" class="fi-btn fi-btn-color-gray" wire:click="addQuickViewLine">Add line</button>
        </div>
    @endif
</div>
