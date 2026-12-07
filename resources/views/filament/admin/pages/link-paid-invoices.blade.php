<x-filament-panels::page>
    <section class="max-w-3xl space-y-3 rounded-xl border border-gray-200 bg-white p-6 dark:border-white/10 dark:bg-white/5">
        <p class="text-sm text-gray-700 dark:text-gray-200">
            Paid invoices without a bank payment: <strong>{{ number_format($this->orphanPaidCount()) }}</strong>.
        </p>
        <p class="text-sm text-gray-600 dark:text-gray-300">
            Linking writes both sides: the bank line points at the invoice, and the invoice paid amount follows that payment. New imports and “Mark as paid” do the same when the match is unique.
        </p>
        @if (filled($lastResult))
            <p class="text-sm font-medium text-gray-950 dark:text-white">{{ $lastResult }}</p>
        @endif
    </section>
</x-filament-panels::page>
