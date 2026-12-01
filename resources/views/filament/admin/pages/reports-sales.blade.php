<x-filament-panels::page>
    @php($report = $this->report())

    @include('filament.admin.partials.sales-matrix-report', [
        'report' => $report,
        'columns' => $report['collections'],
        'editable' => true,
        'filterDescription' => 'Filter by order date and switch between total sum (EUR, without VAT) and meters. Columns are product collections.',
    ])
</x-filament-panels::page>
