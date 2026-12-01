@php
    $lines = \App\Filament\Admin\Resources\Orders\OrderResource::orderLineItemsSummary($order);
    $subtotal = collect($lines)->sum('line_total');
    $shipping = (float) ($order->shipping_cost ?? 0);
    $total = $subtotal + $shipping;
@endphp

<div class="space-y-4 text-sm text-gray-700 dark:text-gray-200" wire:key="order-summary-editor-{{ $order->id }}-{{ count($lines) }}-{{ (int) $subtotal }}">
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Order</p>
            <p>#{{ $order->id }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Customer</p>
            <p>{{ $order->user?->company_name ?: trim(implode(' ', array_filter([$order->user?->name, $order->user?->surname]))) ?: '—' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Status</p>
            <p>{{ $order->status?->getLabel() ?? '—' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Payment status</p>
            <p>{{ $order->paymentSettlementLabel() }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Tracking</p>
            <p>{{ filled($order->tracking_number) ? $order->tracking_number : '—' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Package</p>
            <p>{{ $order->package?->name ?: '—' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Order date</p>
            <p>{{ $order->order_date?->format('Y-m-d H:i') ?: '—' }}</p>
        </div>
    </div>

    <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
        <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
            <thead class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Collection</th>
                    <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Color</th>
                    <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Product code</th>
                    <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Size</th>
                    <th class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Amount</th>
                    <th class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Unit price</th>
                    <th class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Line total</th>
                    <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Comment</th>
                    <th class="px-2 py-2 text-right font-medium text-gray-500 dark:text-gray-400"><span class="sr-only">Actions</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 bg-white dark:divide-gray-700 dark:bg-gray-950">
                @forelse ($lines as $line)
                    <tr wire:key="summary-line-{{ $line['product_id'] }}-{{ $line['amount'] }}">
                        <td class="px-3 py-2">{{ $line['collection'] }}</td>
                        <td class="px-3 py-2">{{ $line['color'] }}</td>
                        <td class="px-3 py-2 font-mono text-xs">{{ $line['product_code'] }}</td>
                        <td class="px-3 py-2">{{ $line['size'] }}</td>
                        <td class="px-3 py-2 text-right">
                            <input
                                type="number"
                                min="0"
                                step="1"
                                inputmode="numeric"
                                class="w-20 rounded border border-gray-300 bg-white px-2 py-1 text-right text-sm text-gray-900 outline-none focus:border-gray-900 dark:border-gray-600 dark:bg-gray-950 dark:text-white"
                                value="{{ (int) $line['amount'] }}"
                                wire:change="updateSummaryLineAmount({{ (int) $line['product_id'] }}, $event.target.value)"
                            />
                        </td>
                        <td class="px-3 py-2 text-right">{{ \App\Support\Money::format($line['unit_price']) }}</td>
                        <td class="px-3 py-2 text-right">{{ \App\Support\Money::format($line['line_total']) }}</td>
                        <td class="px-3 py-2">
                            <input
                                type="text"
                                class="w-full min-w-[8rem] rounded border border-gray-300 bg-white px-2 py-1 text-sm text-gray-900 outline-none focus:border-gray-900 dark:border-gray-600 dark:bg-gray-950 dark:text-white"
                                value="{{ $line['notes'] }}"
                                placeholder="Line note"
                                wire:change="updateSummaryLineNote({{ (int) $line['product_id'] }}, $event.target.value)"
                            />
                        </td>
                        <td class="px-2 py-2 text-right">
                            <button
                                type="button"
                                class="inline-flex h-7 w-7 items-center justify-center rounded text-lg leading-none text-gray-500 hover:bg-red-50 hover:text-red-700 dark:hover:bg-red-950/40 dark:hover:text-red-300"
                                title="Remove line"
                                wire:click="removeSummaryLine({{ (int) $line['product_id'] }})"
                                wire:confirm="Remove this line from the order?"
                            >×</button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="px-3 py-6 text-center text-gray-500 dark:text-gray-400">
                            No items in this order. Add a product below.
                        </td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot class="bg-gray-50 dark:bg-gray-900">
                <tr>
                    <td colspan="6" class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Subtotal</td>
                    <td class="px-3 py-2 text-right font-medium">{{ \App\Support\Money::format($subtotal) }}</td>
                    <td colspan="2"></td>
                </tr>
                <tr>
                    <td colspan="6" class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Shipping</td>
                    <td class="px-3 py-2 text-right font-medium">{{ \App\Support\Money::format($shipping) }}</td>
                    <td colspan="2"></td>
                </tr>
                <tr>
                    <td colspan="6" class="px-3 py-2 text-right font-semibold">Total</td>
                    <td class="px-3 py-2 text-right font-semibold">{{ \App\Support\Money::format($total) }}</td>
                    <td colspan="2"></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
