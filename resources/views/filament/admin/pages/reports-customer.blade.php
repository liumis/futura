<x-filament-panels::page>
    @php($report = $this->report())

    @include('filament.admin.partials.sales-matrix-report', [
        'report' => $report,
        'columns' => $report['months'],
        'editable' => true,
        'filterDescription' => 'Filter by order date and switch between total sum (EUR, without VAT) and meters. Columns are months in the selected range.',
    ])
</x-filament-panels::page>
