<x-filament-panels::page>
    @php
        $report = $this->report();
        $isChart = \App\Services\OpenInvoicesReportBuilder::isChartSide($this->side);
        $canPay = \App\Services\OpenInvoicesReportBuilder::isPayableSide($this->side);
    @endphp

    <section class="fi-report-filters">
        <div class="fi-report-filters__header flex items-start justify-between gap-4">
            <div class="fi-report-filters__heading min-w-0">
                <h2 class="fi-report-filters__title">Open invoices</h2>
                <p class="fi-report-filters__description">
                    Unpaid invoices and contract payments, with days left or overdue. Pay suppliers and contracts from this list.
                </p>
            </div>
            <div class="fi-open-invoices__sides" role="tablist" aria-label="Open invoices view">
                @foreach (\App\Services\OpenInvoicesReportBuilder::sideOptions() as $side => $label)
                    <button
                        type="button"
                        class="fi-open-invoices__side {{ $this->side === $side ? 'is-on' : '' }}"
                        wire:click="setSide('{{ $side }}')"
                        role="tab"
                        aria-selected="{{ $this->side === $side ? 'true' : 'false' }}"
                    >
                        {{ $label }}
                    </button>
                @endforeach
            </div>
        </div>
        @if ($isChart)
            <div class="fi-report-filters__body">
                {{ $this->form }}
            </div>
            <div class="fi-open-invoices__buckets px-4 pb-4" role="tablist" aria-label="Payment status">
                @foreach (\App\Services\InvoicesChartReportBuilder::tableStatusOptions() as $status => $label)
                    <button
                        type="button"
                        class="fi-open-invoices__bucket {{ ($this->data['status'] ?? \App\Services\InvoicesChartReportBuilder::STATUS_ALL) === $status ? 'is-on' : '' }}"
                        wire:click="setChartStatus('{{ $status }}')"
                        role="tab"
                        aria-selected="{{ ($this->data['status'] ?? \App\Services\InvoicesChartReportBuilder::STATUS_ALL) === $status ? 'true' : 'false' }}"
                    >
                        {{ $label }}
                    </button>
                @endforeach
            </div>
        @endif
    </section>

    @if ($isChart)
        @include('filament.admin.components.invoices-chart-panel', [
            'report' => $report,
        ])
    @else
        @include('filament.admin.components.report-stat-summary', [
            'title' => $report['side_label'],
            'description' => 'As of '.$report['as_of'].' · '.$report['open_count'].' open item(s).',
            'stats' => [
                ['label' => 'Open', 'value' => \App\Services\OpenInvoicesReportBuilder::money($report['open_total']).' ('.$report['open_count'].')'],
                ['label' => 'Overdue', 'value' => \App\Services\OpenInvoicesReportBuilder::money($report['overdue_total']).' ('.$report['overdue_count'].')'],
                ['label' => 'Due in 10 days', 'value' => \App\Services\OpenInvoicesReportBuilder::money($report['due_soon_total']).' ('.$report['due_soon_count'].')'],
                ['label' => $report['still_label'], 'value' => \App\Services\OpenInvoicesReportBuilder::money($report['open_total']), 'emphasis' => true],
            ],
            'class' => 'mt-6',
        ])

        <div class="fi-open-invoices__buckets mt-6" role="tablist" aria-label="Aging">
            @foreach (\App\Services\OpenInvoicesReportBuilder::bucketOptions() as $bucket => $label)
                <button
                    type="button"
                    class="fi-open-invoices__bucket {{ $report['bucket'] === $bucket ? 'is-on' : '' }}"
                    wire:click="setBucket('{{ $bucket }}')"
                    role="tab"
                    aria-selected="{{ $report['bucket'] === $bucket ? 'true' : 'false' }}"
                >
                    <span>{{ $label }}</span>
                    <strong>{{ $report['buckets'][$bucket] ?? 0 }}</strong>
                </button>
            @endforeach
        </div>

        <div class="invoice-table-wrap mt-6 overflow-x-auto rounded-xl border border-gray-300 bg-white dark:border-gray-700 dark:bg-gray-900">
            @if ($canPay)
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-300 bg-gray-50 px-4 py-3 dark:border-gray-700 dark:bg-gray-800/40">
                    <div>
                        <p class="text-[10px] font-medium uppercase tracking-[0.14em] text-gray-500">Payments</p>
                        <p class="text-sm text-gray-700 dark:text-gray-200">
                            @if ($this->selectedPayableCount() >= 1)
                                {{ $this->selectedPayableCount() }} selected · edit Pay now for partial SEPA
                            @else
                                Tick rows, set Pay now, then Generate SEPA
                            @endif
                        </p>
                    </div>
                    <div>
                        {{ $this->makeBankPaymentAction }}
                    </div>
                </div>
            @endif
            <table class="invoice-table min-w-full table-auto text-sm">
                <thead class="bg-gray-50 dark:bg-gray-800">
                    <tr>
                        @if ($canPay)
                            <th class="w-10 px-3 py-3 text-left">
                                <input
                                    type="checkbox"
                                    class="rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800"
                                    wire:click="toggleSelectAllPayable"
                                    {{ $this->selectAllPayable && count($this->payableRows()) >= 1 ? 'checked' : '' }}
                                    {{ count($this->payableRows()) === 0 ? 'disabled' : '' }}
                                    title="Select all payable rows"
                                />
                            </th>
                        @endif
                        <th class="px-4 py-3 text-left font-medium text-gray-700 dark:text-gray-200">Company</th>
                        <th class="px-4 py-3 text-left font-medium text-gray-700 dark:text-gray-200">{{ $this->side === \App\Services\OpenInvoicesReportBuilder::SIDE_CONTRACT ? 'Contract' : 'Invoice' }}</th>
                        <th class="px-4 py-3 text-left font-medium text-gray-700 dark:text-gray-200">Due</th>
                        @if ($this->side !== \App\Services\OpenInvoicesReportBuilder::SIDE_CONTRACT)
                            <th class="px-4 py-3 text-left font-medium text-gray-700 dark:text-gray-200">Term</th>
                        @endif
                        <th class="px-4 py-3 text-left font-medium text-gray-700 dark:text-gray-200">Days</th>
                        <th class="px-4 py-3 text-right font-medium text-gray-700 dark:text-gray-200">Total</th>
                        <th class="px-4 py-3 text-right font-medium text-gray-700 dark:text-gray-200">Paid</th>
                        <th class="px-4 py-3 text-right font-medium text-gray-700 dark:text-gray-200">Still open</th>
                        @if ($canPay)
                            <th class="px-4 py-3 text-right font-medium text-gray-700 dark:text-gray-200 whitespace-nowrap">Pay now</th>
                        @endif
                    </tr>
                </thead>
                <tbody class="bg-white dark:bg-gray-900">
                    @forelse ($report['rows'] as $row)
                        @php
                            $payable = $canPay && (bool) ($row['payable'] ?? false);
                            $selected = in_array((string) ($row['selection_key'] ?? ''), $this->selectedRowKeys, true);
                            $payAmount = round((float) ($row['pay_amount'] ?? 0), 2);
                        @endphp
                        <tr @class([
                            'even:bg-gray-50 dark:even:bg-gray-800/40',
                            'bg-warning-50/40 dark:bg-warning-950/20' => $selected,
                        ])>
                            @if ($canPay)
                                <td class="px-3 py-3">
                                    @if ($payable)
                                        <input
                                            type="checkbox"
                                            value="{{ $row['selection_key'] }}"
                                            wire:model.live="selectedRowKeys"
                                            class="rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800"
                                        />
                                    @else
                                        <span class="inline-block w-4"></span>
                                    @endif
                                </td>
                            @endif
                            <td class="px-4 py-3 text-gray-700 dark:text-gray-200">
                                @php($companyUrl = $this->companyUrl($row['contact_id']))
                                @if (filled($companyUrl) && $row['company'] !== '—')
                                    <a href="{{ $companyUrl }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                        {{ $row['company'] }}
                                    </a>
                                @else
                                    <span class="font-medium text-gray-900 dark:text-gray-100">{{ $row['company'] }}</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <a href="{{ $this->rowUrl($row) }}" class="font-medium text-primary-600 hover:underline dark:text-primary-400">
                                    {{ $row['number'] }}
                                </a>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-gray-700 dark:text-gray-200">
                                {{ \App\Services\OpenInvoicesReportBuilder::formatDate($row['due_date']) }}
                            </td>
                            @if ($this->side !== \App\Services\OpenInvoicesReportBuilder::SIDE_CONTRACT)
                                <td class="px-4 py-3 whitespace-nowrap text-gray-700 dark:text-gray-200">
                                    {{ $row['term_days'] }}d
                                </td>
                            @endif
                            <td @class([
                                'px-4 py-3 whitespace-nowrap font-medium',
                                'text-danger-600 dark:text-danger-400' => $row['days_tone'] === 'late',
                                'text-amber-600 dark:text-amber-400' => $row['days_tone'] === 'soon',
                                'text-gray-500 dark:text-gray-400' => in_array($row['days_tone'], ['ok', 'muted'], true),
                            ])>
                                {{ $row['days_label'] }}
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">
                                {{ \App\Services\OpenInvoicesReportBuilder::money($row['total']) }}
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums text-gray-700 dark:text-gray-200">
                                {{ \App\Services\OpenInvoicesReportBuilder::money($row['paid']) }}
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums font-medium text-gray-900 dark:text-gray-100">
                                {{ \App\Services\OpenInvoicesReportBuilder::money($row['outstanding']) }}
                            </td>
                            @if ($canPay)
                                <td class="px-4 py-3 text-right">
                                    @if ($payable)
                                        <input
                                            type="number"
                                            min="0.01"
                                            max="{{ $payAmount }}"
                                            step="0.01"
                                            wire:model.blur="paymentAmounts.{{ $row['selection_key'] }}"
                                            {{ $selected ? '' : 'disabled' }}
                                            class="w-28 border border-gray-300 bg-white px-2 py-1 text-right tabular-nums text-sm text-gray-900 shadow-sm focus:border-primary-500 focus:ring-primary-500 disabled:bg-gray-50 disabled:text-gray-400 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                                            title="Payment amount for SEPA (max {{ number_format($payAmount, 2, '.', '') }})"
                                        />
                                    @else
                                        <span class="text-gray-400">—</span>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $canPay ? ($this->side === \App\Services\OpenInvoicesReportBuilder::SIDE_CONTRACT ? 9 : 10) : 8 }}" class="px-4 py-10 text-center text-sm text-gray-500 dark:text-gray-400">
                                No open invoices in this view.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endif
</x-filament-panels::page>
