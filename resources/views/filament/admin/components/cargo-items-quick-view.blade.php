@php
    use App\Support\Money;

    $lines = \App\Filament\Admin\Resources\Cargos\CargoResource::cargoLineItemsSummary($cargo);
    $goodsTotal = collect($lines)->sum('line_total');
    $shipping = (float) ($cargo->shipping_cost ?? 0);
    $additional = (float) ($cargo->additional_cost ?? 0);
    $full = $goodsTotal + $shipping + $additional;
    $headingBits = array_filter([
        $cargo->supplier?->name,
        filled($cargo->tracking) ? (string) $cargo->tracking : null,
    ]);
@endphp

<div class="space-y-4 text-sm text-gray-700 dark:text-gray-200">
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Warehouse order</p>
            <p>#{{ $cargo->id }}{{ $headingBits !== [] ? ' · '.implode(' · ', $headingBits) : '' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Status</p>
            <p>{{ $cargo->status?->getLabel() ?? '—' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Order / Invoice no</p>
            <p>{{ filled($cargo->tracking) ? $cargo->tracking : '—' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Tracking</p>
            <p>{{ filled($cargo->tracking_number) ? $cargo->tracking_number : '—' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Order date</p>
            <p>{{ $cargo->date_shipped?->format('Y-m-d') ?: '—' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Estimated arrival</p>
            <p>{{ $cargo->estimated_arrival?->format('Y-m-d') ?: '—' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Actual date</p>
            <p>{{ $cargo->actual_date?->format('Y-m-d') ?: '—' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Lines</p>
            <p>{{ count($lines) }}</p>
        </div>
    </div>

    @php($relatedDocs = $cargo->relatedDocumentsList())
    @if ($relatedDocs !== [])
        <div>
            <p class="mb-1 font-medium text-gray-500 dark:text-gray-400">Related documents</p>
            <ul class="list-disc space-y-1 pl-5">
                @foreach ($relatedDocs as $doc)
                    <li>
                        <a
                            href="{{ $doc['web_url'] }}"
                            target="_blank"
                            rel="noopener"
                            class="text-primary-600 underline"
                        >{{ $doc['label'] }}</a>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if ($lines === [])
        <p class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-6 text-center text-gray-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-400">
            No items on this warehouse order.
        </p>
    @else
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Collection</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Color</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Product code</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Size</th>
                        <th class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Qty (rolls)</th>
                        <th class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Unit cost</th>
                        <th class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Line total</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Notes</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 bg-white dark:divide-gray-700 dark:bg-gray-950">
                    @foreach ($lines as $line)
                        <tr>
                            <td class="px-3 py-2">{{ $line['collection'] }}</td>
                            <td class="px-3 py-2">{{ $line['color'] }}</td>
                            <td class="px-3 py-2">{{ $line['product_code'] }}</td>
                            <td class="px-3 py-2">{{ $line['size'] }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ number_format($line['amount']) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ Money::format($line['unit_cost']) }}</td>
                            <td class="px-3 py-2 text-right tabular-nums">{{ Money::format($line['line_total']) }}</td>
                            <td class="px-3 py-2">{{ $line['notes'] !== '' ? $line['notes'] : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <td colspan="6" class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Goods</td>
                        <td class="px-3 py-2 text-right font-medium tabular-nums">{{ Money::format($goodsTotal) }}</td>
                        <td></td>
                    </tr>
                    <tr>
                        <td colspan="6" class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Shipping</td>
                        <td class="px-3 py-2 text-right font-medium tabular-nums">{{ Money::format($shipping) }}</td>
                        <td></td>
                    </tr>
                    @if ($additional > 0)
                        <tr>
                            <td colspan="6" class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Additional</td>
                            <td class="px-3 py-2 text-right font-medium tabular-nums">{{ Money::format($additional) }}</td>
                            <td></td>
                        </tr>
                    @endif
                    <tr>
                        <td colspan="6" class="px-3 py-2 text-right font-semibold">Full cost</td>
                        <td class="px-3 py-2 text-right font-semibold tabular-nums">{{ Money::format($full) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</div>
