<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\DocumentTemplate;
use App\Models\Invoice;
use App\Support\Money;
use App\Support\PdfBilingual;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;

class PvmReportPdfGenerator
{
    /**
     * @param  iterable<int, Invoice>  $invoices
     * @param  array<string, mixed>  $filters
     */
    public static function generate(iterable $invoices, array $filters = []): string
    {
        return Pdf::loadView('pdf.pvm-report', self::build($invoices, $filters))
            ->setPaper('a4', 'landscape')
            ->output();
    }

    /**
     * @param  iterable<int, Invoice>  $invoices
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function build(iterable $invoices, array $filters = []): array
    {
        $invoices = Collection::make($invoices);
        $summary = PvmReportBuilder::build($invoices);

        $lines = $invoices->map(function (Invoice $invoice): array {
            $invoice->loadMissing(['contact', 'vatRate']);
            $direction = PvmReportBuilder::direction($invoice);

            return [
                'date' => $invoice->invoice_date?->format('Y-m-d') ?? '—',
                'invoice_number' => $invoice->displayNumber(),
                'company' => $invoice->contact?->company_name ?: '—',
                'direction' => self::bilingual(PvmReportBuilder::directionLabel($direction)),
                'rate' => self::bilingual(PvmReportBuilder::rateLabel($invoice->vatRate)),
                'base' => Money::format((float) $invoice->sum_without_vat),
                'vat' => Money::format((float) $invoice->vat),
                'total' => Money::format((float) $invoice->sum_inc_vat),
                'base_raw' => round((float) $invoice->sum_without_vat, 2),
                'vat_raw' => round((float) $invoice->vat, 2),
                'total_raw' => round((float) $invoice->sum_inc_vat, 2),
            ];
        })->values();

        $groups = collect($summary['groups'])->map(function (array $group): array {
            return [
                ...$group,
                'rate_label' => self::bilingual($group['rate_label']),
                'sales_base_label' => Money::format($group['sales_base']),
                'output_vat_label' => Money::format($group['output_vat']),
                'purchase_base_label' => Money::format($group['purchase_base']),
                'input_vat_label' => Money::format($group['input_vat']),
            ];
        });

        $periodLabel = filled($filters['period_label'] ?? null)
            ? (string) $filters['period_label']
            : 'All dates';
        $companyLabel = filled($filters['company_label'] ?? null)
            ? (string) $filters['company_label']
            : 'All companies';
        $directionLabel = filled($filters['direction_label'] ?? null)
            ? (string) $filters['direction_label']
            : 'All invoices';

        $labels = DocumentTemplate::bilingualLabels(DocumentTemplate::KEY_PVM_REPORT, [
            'title' => 'PVM ataskaita',
            'subtitle' => 'Pridėtinės vertės mokestis',
            'summary' => 'PVM suvestinė',
            'payable' => 'PVM mokėtinas',
            'refundable' => 'PVM grąžintinas',
            'invoices' => 'Sąskaitos faktūros',
            'empty_summary' => 'Šiuo laikotarpiu PVM sumų nėra.',
            'empty_invoices' => 'Šiuo laikotarpiu sąskaitų faktūrų nėra.',
            'rate' => 'Tarifas',
            'sales_net' => 'Pardavimai be PVM',
            'output_vat' => 'Pardavimo PVM',
            'purchase_net' => 'Pirkimai be PVM',
            'input_vat' => 'Pirkimo PVM',
            'formula' => '(pardavimo − pirkimo)',
            'unclassified' => 'Nesuklasifikuotas PVM',
            'unclassified_note' => 'nurodytas žemiau ir į mokėtiną sumą neįtrauktas.',
            'invoice_no' => 'Sąskaitos Nr.',
            'type' => 'Tipas',
            'net' => 'Be PVM',
            'vat' => 'PVM',
            'note_sales' => 'Pardavimo sąskaitos (pajamų tipo) = pardavimo PVM',
            'note_purchase' => 'Pirkimo sąskaitos (išlaidų tipo) = pirkimo PVM',
        ], [
            'title' => 'PVM report',
            'subtitle' => 'Value added tax',
            'summary' => 'PVM summary',
            'payable' => 'PVM payable',
            'refundable' => 'PVM refundable',
            'invoices' => 'Invoices',
            'empty_summary' => 'No PVM amounts for this period.',
            'empty_invoices' => 'No invoices for this period.',
            'rate' => 'Rate',
            'sales_net' => 'Sales net',
            'output_vat' => 'Output VAT',
            'purchase_net' => 'Purchase net',
            'input_vat' => 'Input VAT',
            'formula' => '(output − input)',
            'unclassified' => 'Unclassified VAT',
            'unclassified_note' => 'is listed below and is not included in payable.',
            'invoice_no' => 'Invoice no',
            'type' => 'Type',
            'net' => 'Net',
            'vat' => 'VAT',
            'note_sales' => 'Sales invoices (income type) = output VAT',
            'note_purchase' => 'Purchase invoices (expense type) = input VAT',
        ]);

        return [
            'company' => CompanySetting::instance(),
            'title' => $labels['title'],
            'subtitle' => $labels['subtitle'],
            't' => [
                ...PdfBilingual::common(),
                ...$labels,
            ],
            'periodLabel' => PdfBilingual::filterLabel($periodLabel),
            'companyLabel' => PdfBilingual::filterLabel($companyLabel),
            'directionLabel' => PdfBilingual::filterLabel($directionLabel),
            'lines' => $lines,
            'groups' => $groups,
            'salesBaseLabel' => Money::format($summary['sales_base']),
            'purchaseBaseLabel' => Money::format($summary['purchase_base']),
            'outputVatLabel' => Money::format($summary['output_vat']),
            'inputVatLabel' => Money::format($summary['input_vat']),
            'payableLabel' => Money::format($summary['payable']),
            'payable' => $summary['payable'],
            'isPayable' => $summary['is_payable'],
            'unclassifiedVat' => $summary['unclassified_vat'],
            'unclassifiedVatLabel' => Money::format($summary['unclassified_vat']),
            'generatedAt' => now()->format('Y-m-d H:i:s'),
        ];
    }

    private static function bilingual(string $label): string
    {
        return match ($label) {
            'Sales' => PdfBilingual::pair('Pardavimai', 'Sales'),
            'Purchases' => PdfBilingual::pair('Pirkimai', 'Purchases'),
            'Unclassified' => PdfBilingual::pair('Nesuklasifikuota', 'Unclassified'),
            'No rate' => PdfBilingual::pair('Nėra tarifo', 'No rate'),
            default => $label,
        };
    }
}
