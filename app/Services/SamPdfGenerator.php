<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\DocumentTemplate;
use App\Support\PdfBilingual;
use Barryvdh\DomPDF\Facade\Pdf;

class SamPdfGenerator
{
    public static function generate(int $year, int $month): string
    {
        return Pdf::loadView('pdf.sam-declaration', self::build($year, $month))
            ->setPaper('a4', 'portrait')
            ->output();
    }

    /**
     * @return array<string, mixed>
     */
    public static function build(int $year, int $month): array
    {
        $report = SamReportBuilder::build($year, $month);
        $company = CompanySetting::instance();
        $subtitleVars = [
            'payment_code' => $report['payment_code'],
            'period_label' => $report['period_label'],
        ];
        $key = DocumentTemplate::KEY_SAM_DECLARATION;
        $labels = DocumentTemplate::bilingualLabels($key, [
            'title' => 'SAM — Sodros įmokų suvestinė',
            'sig_prepared' => 'Parengė',
            'sig_director' => 'Direktorius',
            'note' => 'Suvestinė pagal sistemos DU duomenis (ne oficiali Sodros forma).',
        ], [
            'title' => 'SAM — Sodra contributions summary',
            'sig_prepared' => 'Prepared by',
            'sig_director' => 'Director',
            'note' => 'Summary from payroll data (not an official Sodra form).',
        ]);

        return [
            ...$report,
            'title' => $labels['title'],
            'subtitle' => PdfBilingual::pair(
                DocumentTemplate::text($key, 'subtitle_lt', $subtitleVars, 'Mokėjimo kodas {{payment_code}} · {{period_label}}'),
                DocumentTemplate::text($key, 'subtitle_en', $subtitleVars, 'Payment code {{payment_code}} · {{period_label}}'),
            ),
            't' => $labels,
            'logoDataUri' => self::logoDataUri(),
            'companyName' => $report['company_name'],
            'companyId' => $report['company_id'],
            'companyAddress' => $report['company_address'],
            'companyEmail' => $report['company_email'],
            'companyPhone' => $report['company_phone'],
            'directorLabel' => filled($company->contact_name) ? (string) $company->contact_name : '',
            'generatedAt' => now()->format('Y-m-d H:i'),
        ];
    }

    private static function logoDataUri(): ?string
    {
        $pngPath = public_path('images/logo-invoice.png');

        if (is_readable($pngPath)) {
            $contents = file_get_contents($pngPath);
            if ($contents !== false) {
                return 'data:image/png;base64,'.base64_encode($contents);
            }
        }

        $svgPath = public_path('images/logo.svg');

        if (! is_readable($svgPath)) {
            return null;
        }

        $contents = file_get_contents($svgPath);

        return $contents !== false
            ? 'data:image/svg+xml;base64,'.base64_encode($contents)
            : null;
    }
}
