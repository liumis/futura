<x-filament-panels::page>
    <section class="fi-report-filters">
        <div class="fi-report-filters__header">
            <div class="fi-report-filters__heading min-w-0">
                <h2 class="fi-report-filters__title">Filters</h2>
                <p class="fi-report-filters__description">Sodra SAM — monthly employee + employer contributions. Same salary-date month as GPM313.</p>
            </div>
        </div>
        <div class="fi-report-filters__body">
            {{ $this->form }}
        </div>
    </section>

    @include('filament.admin.components.report-generated-files')

    @php
        $report = $this->report();
    @endphp

    @include('filament.admin.components.report-stat-summary', [
        'title' => 'SAM totals',
        'description' => $report['period_label'].' · '.$report['company_name'].(filled($report['company_id']) ? ' · įm. k. '.$report['company_id'] : ''),
        'footer' => $report['employee_count'].' payroll line(s). Payment code '.$report['payment_code'].'.',
        'stats' => [
            ['label' => 'Gross', 'value' => $report['gross_total_label'], 'hint' => 'Wage base'],
            ['label' => 'Sodra employee', 'value' => $report['sodra_employee_label'], 'hint' => 'Withheld from pay'],
            ['label' => 'Sodra employer', 'value' => $report['sodra_employer_label'], 'hint' => 'Employer share'],
            ['label' => 'Sodra total', 'value' => $report['sodra_total_label'], 'hint' => 'To Sodra', 'emphasis' => true],
        ],
        'class' => 'mt-6',
    ])

    <div class="mt-6">
        {{ $this->table }}
    </div>
</x-filament-panels::page>
