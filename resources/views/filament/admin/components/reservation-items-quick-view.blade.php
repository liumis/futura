@php
    $lines = $reservation->lineItemsSummary();
    $total = collect($lines)->sum('line_total');
    $status = $reservation->statusEnum();
    $showCustomer = (bool) ($showCustomer ?? false);
@endphp

<div class="space-y-4 text-sm text-gray-700 dark:text-gray-200">
    <div class="rounded-lg border border-gray-300 p-4 dark:border-gray-600">
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Reservation</p>
            <p>#{{ $reservation->id }}</p>
        </div>

        @if ($showCustomer)
            <div>
                <p class="font-medium text-gray-500 dark:text-gray-400">Customer</p>
                <p>{{ $reservation->user?->company_name ?: trim(implode(' ', array_filter([$reservation->user?->name, $reservation->user?->surname]))) ?: '—' }}</p>
            </div>
        @endif

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Status</p>
            <p>{{ $status?->label() ?? '—' }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Reserved till</p>
            <p>{{ $reservation->reservedUntilLabel() }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Items</p>
            <p>{{ $reservation->itemCount() }}</p>
        </div>

        <div>
            <p class="font-medium text-gray-500 dark:text-gray-400">Pallets</p>
            <p>{{ $reservation->palletCount() }}</p>
        </div>
    </div>

    <div class="mt-4">
        <p class="font-medium text-gray-500 dark:text-gray-400">Comment</p>
        <p>{{ filled($reservation->warehouse_comment) ? $reservation->warehouse_comment : '—' }}</p>
    </div>
    </div>

    @if ($lines === [])
        <p class="rounded-lg border border-gray-300 bg-gray-50 px-4 py-6 text-center text-gray-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-400">
            No items in this reservation.
        </p>
    @else
        <div class="overflow-x-auto rounded-lg border border-gray-300 dark:border-gray-600">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                <thead class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Collection</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Color</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Product code</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Size</th>
                        <th class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Amount</th>
                        <th class="px-3 py-2 text-left font-medium text-gray-500 dark:text-gray-400">Availability</th>
                        <th class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Unit price</th>
                        <th class="px-3 py-2 text-right font-medium text-gray-500 dark:text-gray-400">Line total</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 bg-white dark:divide-gray-700 dark:bg-gray-950">
                    @foreach ($lines as $line)
                        <tr>
                            <td class="px-3 py-2">{{ $line['collection'] }}</td>
                            <td class="px-3 py-2">{{ $line['color'] }}</td>
                            <td class="px-3 py-2">{{ $line['product_code'] }}</td>
                            <td class="px-3 py-2">{{ $line['size'] }}</td>
                            <td class="px-3 py-2 text-right">{{ number_format($line['amount']) }}</td>
                            <td class="px-3 py-2">{{ $line['availability'] }}</td>
                            <td class="px-3 py-2 text-right">{{ \App\Support\Money::format($line['unit_price']) }}</td>
                            <td class="px-3 py-2 text-right">{{ \App\Support\Money::format($line['line_total']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-gray-50 dark:bg-gray-900">
                    <tr>
                        <td colspan="7" class="px-3 py-2 text-right font-semibold">Total</td>
                        <td class="px-3 py-2 text-right font-semibold">{{ \App\Support\Money::format($total) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</div>
