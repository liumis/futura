<?php

namespace App\Support;

use App\Services\DocumentTemplateRenderer;

/**
 * Sample HTML preview for Document templates edit form.
 */
final class DocumentTemplatePreview
{
    /**
     * @return array<string, string>
     */
    public static function sampleVars(): array
    {
        return [
            'days_phrase' => '7 (septynias) darbo dienas',
            'from' => '2026-12-21',
            'to' => '2026-12-31',
            'leave_type' => 'Kasmetinės atostogos',
            'salary_month' => 'gruodžio',
            'employee' => 'Žaneta Jocienė',
            'position' => 'vyr. buhalterė',
            'position_suffix' => ' (vyr. buhalterė)',
            'position_en' => 'chief accountant',
            'company_name' => 'Futura Textiles Europe, UAB',
            'invoice_reference' => 'SF-2026-001',
            'payment_code' => '298',
            'period_label' => '2026 m. gruodžio mėn.',
            'period_en' => 'December 2026',
            'payment_date' => '2026-12-18',
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return list<array{label: string, lt: string, en: string, bilingual: string, prose: bool}>
     */
    public static function rows(array $fields): array
    {
        $normalized = [];
        foreach ($fields as $name => $value) {
            if (! is_string($name)) {
                continue;
            }
            $normalized[$name] = is_scalar($value) ? (string) $value : '';
        }

        $vars = self::sampleVars();
        $bases = [];

        foreach (array_keys($normalized) as $name) {
            if (str_ends_with($name, '_lt')) {
                $bases[substr($name, 0, -3)] = true;
            } elseif (str_ends_with($name, '_en')) {
                $bases[substr($name, 0, -3)] = true;
            } else {
                $bases[$name] = true;
            }
        }

        $rows = [];
        foreach (array_keys($bases) as $base) {
            $ltRaw = $normalized[$base.'_lt'] ?? ($normalized[$base] ?? '');
            $enRaw = $normalized[$base.'_en'] ?? '';

            if ($ltRaw === '' && $enRaw === '' && ! array_key_exists($base, $normalized)) {
                continue;
            }

            // Lone non-suffixed key (rare) — show as LT only.
            if (! array_key_exists($base.'_lt', $normalized) && ! array_key_exists($base.'_en', $normalized)) {
                $ltRaw = $normalized[$base] ?? '';
                $enRaw = '';
            }

            $lt = DocumentTemplateRenderer::render($ltRaw, $vars);
            $en = DocumentTemplateRenderer::render($enRaw, $vars);
            $prose = preg_match('/(body|intro|point|note|footer|conditions|rule|closing)/i', $base) === 1;

            $rows[] = [
                'label' => str_replace('_', ' ', $base),
                'lt' => $lt,
                'en' => $en,
                'bilingual' => PdfBilingual::pair($lt, $en),
                'prose' => $prose,
            ];
        }

        return $rows;
    }
}
