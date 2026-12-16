<x-filament-panels::page>
    <section class="fi-report-filters">
        <div class="fi-report-filters__header">
            <div class="fi-report-filters__heading min-w-0">
                <h2 class="fi-report-filters__title">Filters</h2>
                <p class="fi-report-filters__description">
                    Darbo užmokesčio priskaitymo žiniaraštis — filter by month and employee, then generate the branded PDF journal.
                </p>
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
        'title' => 'Payroll accrual journal',
        'description' => $report['period_label'].' · '.$report['company_name'].(filled($report['company_id']) ? ' · įm. k. '.$report['company_id'] : ''),
        'footer' => $report['payment_count'].' payment(s). Cancelled payments are excluded. PDF matches the Excel DU journal layout.',
        'stats' => [
            ['label' => 'Gross accruals', 'value' => $report['gross_label'], 'hint' => 'Iš viso priskaitymai'],
            ['label' => 'GPM', 'value' => $report['gpm_label'], 'hint' => 'Withheld income tax'],
            ['label' => 'Employer VSD', 'value' => $report['sodra_employer_label'], 'hint' => 'VISO SODRAI SAM (employer part)'],
            ['label' => 'Net to pay', 'value' => $report['net_label'], 'hint' => 'Išmokėti', 'emphasis' => true],
        ],
        'class' => 'mt-6',
    ])

    <div class="mt-6">
        {{ $this->table }}
    </div>
</x-filament-panels::page>
