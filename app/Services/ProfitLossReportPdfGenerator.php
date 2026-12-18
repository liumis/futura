<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\DocumentTemplate;
use App\Models\InvoiceCode;
use App\Support\Money;
use App\Support\PdfBilingual;
use Barryvdh\DomPDF\Facade\Pdf;

class ProfitLossReportPdfGenerator
{
    /**
     * @param  iterable<int, InvoiceCode>  $codes
     * @param  array{
     *     from?: string|null,
     *     until?: string|null,
     *     contact_id?: int|string|null,
     *     period_label?: string,
     *     supplier_label?: string
     * }  $filters
     */
    public static function generate(iterable $codes, array $filters = []): string
    {
        return Pdf::loadView('pdf.profit-loss-statement', self::build($codes, $filters))
            ->setPaper('a4', 'portrait')
            ->output();
    }

    /**
     * @param  iterable<int, InvoiceCode>  $codes
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function build(iterable $codes, array $filters = []): array
    {
        $statement = ProfitLossStatementBuilder::build($codes);

        $periodLabel = filled($filters['period_label'] ?? null)
            ? (string) $filters['period_label']
            : 'All dates';
        $supplierLabel = filled($filters['supplier_label'] ?? null)
            ? (string) $filters['supplier_label']
            : 'All suppliers';

        $lines = collect($statement['lines'])->map(function (array $line): array {
            return [
                ...$line,
                'amount_label' => Money::format($line['amount']),
            ];
        });

        $labels = DocumentTemplate::bilingualLabels(DocumentTemplate::KEY_PROFIT_LOSS_STATEMENT, [
            'title' => 'Pelno (nuostolių) ataskaita',
            'subtitle' => 'Pajamos ir sąnaudos',
            'revenue' => 'Pajamos',
            'expenses' => 'Sąnaudos',
            'net_profit' => 'Grynasis pelnas',
            'net_loss' => 'Grynasis nuostolis',
            'note' => 'Pajamos (5 klasė) = kreditas − debetas; sąnaudos (6 klasė) = debetas − kreditas.',
            'line' => 'Eilutė',
            'amount' => 'Suma',
        ], [
            'title' => 'Profit (loss) statement',
            'subtitle' => 'Income and expenses',
            'revenue' => 'Revenue',
            'expenses' => 'Expenses',
            'net_profit' => 'Net profit',
            'net_loss' => 'Net loss',
            'note' => 'Income (class 5) = credit − debit; expenses (class 6) = debit − credit.',
            'line' => 'Line',
            'amount' => 'Amount',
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
            'supplierLabel' => PdfBilingual::filterLabel($supplierLabel),
            'lines' => $lines,
            'revenue' => $statement['revenue'],
            'expenses' => $statement['expenses'],
            'net' => $statement['net'],
            'isProfit' => $statement['is_profit'],
            'revenueLabel' => Money::format($statement['revenue']),
            'expensesLabel' => Money::format($statement['expenses']),
            'netLabel' => Money::format($statement['net']),
            'generatedAt' => now()->format('Y-m-d H:i:s'),
        ];
    }
}
