@php
    use App\Filament\Admin\Support\ProductCatalogPicker;
    use App\Filament\Admin\Support\ProductLineItemCard;
    use App\Support\Money;

    /** @var list<array{key: string, heading: string, products: list<\App\Models\Product>, color_stock: array<int, float>, forecast?: array<int, array{months: float|null, months_label: string|null, tooltip: string}>}> $collections */
    $collections = $collections ?? [];
    $amounts = is_array($amounts ?? null) ? $amounts : [];
    $costs = is_array($costs ?? null) ? $costs : [];
    $notes = is_array($notes ?? null) ? $notes : [];
    $isEdit = (bool) ($isEdit ?? false);
    $linesEditable = (bool) ($linesEditable ?? true);

    $formatMeters = static function (float $meters): string {
        return rtrim(rtrim(number_format($meters, 2, '.', ''), '0'), '.').'m';
    };
@endphp

{{-- List-grid for plain HTML rows: ships with HTML so stale theme.css cannot leave rows stacked. --}}
@once
    <style>
        .fi-cargo-order-row:not(.fi-sc) {
            display: grid !important;
            grid-template-columns: 2.25rem minmax(7rem, 1.4fr) minmax(5.5rem, 1fr) minmax(12rem, 1.6fr) minmax(9rem, 1fr) minmax(7rem, 0.9fr);
            align-items: center;
            gap: 0.35rem 0.65rem;
            min-width: 52rem;
        }
        .fi-cargo-order-wrap--grid .fi-cargo-order-row:not(.fi-sc) {
            display: flex !important;
            flex-direction: column;
            grid-template-columns: none;
            min-width: 0;
            gap: 0.25rem;
        }
        .fi-cargo-order-meta-months {
            white-space: nowrap;
            font-size: 12px;
            font-weight: 500;
            color: #6b7280;
        }
        .fi-cargo-order-row:not(.fi-sc) .fi-cargo-order-order-line {
            display: grid !important;
            grid-template-columns: minmax(4.5rem, 1fr) auto;
            align-items: center;
            gap: 0.5rem;
            min-width: 0;
        }
    </style>
@endonce

@include('filament.admin.components.cargo-order-table-chrome', [
    'headings' => ['', 'Color / product', 'Code', 'Stock', 'Amount / cost', 'Notes'],
])

@forelse ($collections as $collection)
    @php
        $sectionKey = $collection['key'];
        $heading = $collection['heading'];
        $products = $collection['products'];
        $colorStockMetersById = $collection['color_stock'];
        $forecastByColorId = is_array($collection['forecast'] ?? null) ? $collection['forecast'] : [];
        $productIds = array_map(
            static fn ($product): int => (int) $product->id,
            $products,
        );
    @endphp
    <div
        class="fi-cargo-order-collection"
        data-collection-key="{{ $sectionKey }}"
        data-fi-order-section="1"
        data-fi-order-product-ids="{{ json_encode(array_values($productIds)) }}"
    >
        {!! ProductCatalogPicker::collectionHeadingHtml($heading) !!}

        @foreach ($products as $product)
            @php
                $productId = (int) $product->id;
                $search = strtolower(trim(implode(' ', array_filter([
                    $heading,
                    $product->color?->color_name,
                    $product->color?->color_code,
                    $product->product_code,
                    $product->alternative_code,
                    $product->name,
                ], fn ($value): bool => filled($value)))));

                $colorId = (int) ($product->color_id ?? 0);
                $recommended = (int) ($product->color?->recommended_stock ?? 200);
                $stockMeters = $product->stockMeters();
                $sizeMeters = $product->sizeMeters();
                $rolls = (int) $product->current_amount;
                $colorStockMeters = $colorId > 0
                    ? (float) ($colorStockMetersById[$colorId] ?? $stockMeters)
                    : $stockMeters;
                $isLowStock = $colorId > 0 && $recommended > 0 && $colorStockMeters < $recommended;
                $forecast = $colorId > 0 && is_array($forecastByColorId[$colorId] ?? null)
                    ? $forecastByColorId[$colorId]
                    : null;
                $monthsLabel = is_array($forecast) ? ($forecast['months_label'] ?? null) : null;
                $forecastTooltip = is_array($forecast) ? trim((string) ($forecast['tooltip'] ?? '')) : '';

                $amount = (int) ($amounts[(string) $productId] ?? $amounts[$productId] ?? 0);
                $unitCost = $costs[(string) $productId] ?? $costs[$productId] ?? $product->collectionUnitCost();
                $note = (string) ($notes[(string) $productId] ?? $notes[$productId] ?? '');

                $formulaHtml = $sizeMeters !== null
                    ? e($formatMeters($sizeMeters)).' × '.e((string) $rolls).' = '
                        .'<strong class="fi-cargo-order-meta-total">'.e($formatMeters($stockMeters)).'</strong>'
                    : e((string) $rolls).' pcs';

                $recommendedControl = $colorId > 0
                    ? '<button type="button"'
                        .' class="fi-cargo-order-rec-btn"'
                        .' data-recommended-stock="1"'
                        .' data-color-id="'.$colorId.'"'
                        .' data-recommended-value="'.$recommended.'"'
                        .' title="Edit recommended stock">'
                        .'<span data-rec-label>'.$recommended.'</span> m'
                        .'</button>'
                    : '<span class="fi-cargo-order-rec-btn is-disabled">'.$recommended.' m</span>';

                $rowClass = 'fi-cargo-order-row';
                if ($isLowStock) {
                    $rowClass .= ' fi-cargo-order-row--low-stock';
                }
                if ($amount > 0) {
                    $rowClass .= ' fi-cargo-order-row--ordered';
                }
            @endphp

            <div
                class="{{ $rowClass }}"
                data-search="{{ e($search) }}"
                data-stock-meters="{{ $colorStockMeters }}"
                data-recommended-meters="{{ $recommended }}"
                data-color-id="{{ $colorId }}"
            >
                <div>{!! ProductLineItemCard::thumbHtml($product) !!}</div>
                <div class="fi-cargo-order-name">{{ $product->color?->color_name ?? '—' }}</div>
                <div class="fi-cargo-order-code" @if ($forecastTooltip !== '') title="{{ $forecastTooltip }}" @endif>{{ $product->oldSystemCode() }}</div>
                <div class="fi-cargo-order-meta" title="{{ $forecastTooltip !== '' ? $forecastTooltip : $formatMeters($stockMeters).' in stock' }}">
                    <span class="fi-cargo-order-meta-formula">{!! $formulaHtml !!}</span>
                    <span class="fi-cargo-order-meta-rec">({!! $recommendedControl !!})</span>
                    @if (filled($monthsLabel))
                        <span class="fi-cargo-order-meta-months">{{ $monthsLabel }}</span>
                    @endif
                </div>
                <div class="fi-cargo-order-order-line">
                    <div class="fi-cargo-order-amount">
                        <input
                            type="number"
                            min="0"
                            step="1"
                            inputmode="numeric"
                            value="{{ $amount }}"
                            data-cargo-product-amount="{{ $productId }}"
                            class="fi-input block w-full"
                            @disabled(! $linesEditable)
                        />
                    </div>
                    <div class="fi-cargo-order-cost">
                        @if ($isEdit)
                            <input
                                type="number"
                                min="0"
                                step="0.01"
                                value="{{ $unitCost }}"
                                data-cargo-product-cost="{{ $productId }}"
                                class="fi-input block w-full"
                                @disabled(! $linesEditable)
                            />
                        @else
                            <span>{{ Money::format($product->collectionUnitCost()) }}</span>
                        @endif
                    </div>
                </div>
                <div class="fi-cargo-order-notes">
                    <input
                        type="text"
                        maxlength="2000"
                        placeholder="Notes"
                        value="{{ $note }}"
                        data-cargo-product-note="{{ $productId }}"
                        class="fi-input block w-full"
                        @disabled(! $linesEditable)
                    />
                </div>
            </div>
        @endforeach
    </div>
@empty
    <div class="fi-cargo-order-empty-supplier text-sm text-gray-500 dark:text-gray-400">
        No artificial leather products for this supplier.
    </div>
@endforelse
