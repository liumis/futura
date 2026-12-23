<?php

use App\Models\DocumentTemplate;
use Illuminate\Database\Migrations\Migration;

/**
 * Replace stored default month-name wording with ISO numeric dates.
 */
return new class extends Migration
{
    public function up(): void
    {
        DocumentTemplate::syncFromCatalog();

        $replacements = [
            DocumentTemplate::KEY_LEAVE_REQUEST_PRASYMAS => [
                'payment_with_salary_lt' => [
                    'Atostoginius, prašau išmokėti kartu su {{salary_month}} mėn. atlyginimu.' => 'Atostoginius, prašau išmokėti kartu su {{salary_month}} atlyginimu.',
                ],
            ],
            DocumentTemplate::KEY_LEAVE_REQUEST_ISAKYMAS => [
                'annual_payment_with_salary_lt' => [
                    'Atostoginius išmokėti kartu su atlyginimu už {{salary_month}} mėn.' => 'Atostoginius išmokėti kartu su atlyginimu už {{salary_month}}.',
                ],
            ],
            DocumentTemplate::KEY_EMPLOYEE_PAYSLIP => [
                'period_lt' => [
                    'Už {{year}} m. {{month_genitive}} mėn.' => 'Už {{period}}',
                ],
                'period_en' => [
                    'For {{month_year_en}}' => 'For {{period}}',
                ],
            ],
        ];

        foreach ($replacements as $key => $fields) {
            $template = DocumentTemplate::query()->where('key', $key)->first();
            if (! $template instanceof DocumentTemplate) {
                continue;
            }

            $map = $template->fieldMap();
            $changed = false;
            foreach ($fields as $field => $mapValues) {
                $current = $map[$field] ?? null;
                if (is_string($current) && isset($mapValues[$current])) {
                    $map[$field] = $mapValues[$current];
                    $changed = true;
                }
            }

            if ($changed) {
                $template->forceFill(['fields' => $map])->save();
            }
        }
    }

    public function down(): void
    {
        // ISO wording stays.
    }
};
