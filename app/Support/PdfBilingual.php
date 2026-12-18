<?php

namespace App\Support;

use App\Models\DocumentTemplate;

/**
 * Helpers for bilingual system PDFs (same idea as InvoicePdfTranslator).
 */
class PdfBilingual
{
    /**
     * Join LT and EN into one label: "Lietuviškai / English".
     * Identical or blank sides collapse to a single string.
     */
    public static function pair(?string $lt, ?string $en): string
    {
        $lt = trim((string) $lt);
        $en = trim((string) $en);

        if ($lt === '' && $en === '') {
            return '';
        }

        if ($lt === '') {
            return $en;
        }

        if ($en === '' || mb_strtolower($lt) === mb_strtolower($en)) {
            return $lt;
        }

        return $lt.' / '.$en;
    }

    /**
     * Merge parallel LT/EN dictionaries into bilingual labels.
     *
     * @param  array<string, string>  $lt
     * @param  array<string, string>  $en
     * @return array<string, string>
     */
    public static function merge(array $lt, array $en): array
    {
        $keys = array_unique([...array_keys($lt), ...array_keys($en)]);
        $out = [];

        foreach ($keys as $key) {
            $out[$key] = self::pair($lt[$key] ?? null, $en[$key] ?? null);
        }

        return $out;
    }

    /**
     * Bilingual labels shared by the system report PDFs.
     *
     * @return array<string, string>
     */
    public static function common(): array
    {
        return DocumentTemplate::bilingualLabels(DocumentTemplate::KEY_REPORT_PDF_COMMON, [
            'company' => 'Įmonė',
            'company_id' => 'Įmonės kodas',
            'generated' => 'Sugeneruota',
            'total' => 'Iš viso',
            'code' => 'Kodas',
            'name' => 'Pavadinimas',
            'date' => 'Data',
            'debit' => 'Debetas',
            'credit' => 'Kreditas',
            'balanced' => 'Subalansuota',
            'differ' => 'Debetas ir kreditas skiriasi',
            'lines_unit' => 'eil.',
        ], [
            'company' => 'Company',
            'company_id' => 'Company ID',
            'generated' => 'Generated',
            'total' => 'Total',
            'code' => 'Code',
            'name' => 'Name',
            'date' => 'Date',
            'debit' => 'Debit',
            'credit' => 'Credit',
            'balanced' => 'Balanced',
            'differ' => 'Debit and credit differ',
            'lines_unit' => 'line(s)',
        ]);
    }

    /**
     * Make the default (English) report filter labels bilingual; other values pass through.
     */
    public static function filterLabel(string $value): string
    {
        return match ($value) {
            'All dates' => self::pair('Visi laikotarpiai', 'All dates'),
            'All suppliers' => self::pair('Visi tiekėjai', 'All suppliers'),
            'All companies' => self::pair('Visos įmonės', 'All companies'),
            'All invoices' => self::pair('Visos sąskaitos', 'All invoices'),
            'All package profiles' => self::pair('Visi pakuočių profiliai', 'All package profiles'),
            default => $value,
        };
    }

    /**
     * Stacked bilingual body paragraphs for formal letters / orders.
     *
     * @return array{0: string, 1: string} [ltHtml, enHtml] — already escaped when using e()
     */
    public static function stackedParagraphs(string $lt, string $en): array
    {
        return [trim($lt), trim($en)];
    }
}
