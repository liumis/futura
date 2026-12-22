<?php

use App\Models\DocumentTemplate;
use Illuminate\Database\Migrations\Migration;

/**
 * Replace the VDU acronym on the leave-pay calculation template with
 * "vidutinis darbo užmokestis" / "average wage", and drop the numbered
 * monthly heading now that excluded periods are no longer listed.
 */
return new class extends Migration
{
    public function up(): void
    {
        $template = DocumentTemplate::query()
            ->where('key', DocumentTemplate::KEY_LEAVE_PAYMENT_VDU)
            ->first();

        if (! $template instanceof DocumentTemplate) {
            return;
        }

        $fields = $template->fieldMap();
        $replacements = [
            'title_lt' => ['Atostoginių / VDU skaičiavimas', 'Atostoginių / vidutinio darbo užmokesčio skaičiavimas'],
            'title_en' => ['Leave pay / average wage (VDU) calculation', 'Leave pay / average wage calculation'],
            'section_monthly_lt' => ['1. Mėnesių suvestinė', 'Mėnesių suvestinė'],
            'section_monthly_en' => ['1. Monthly summary', 'Monthly summary'],
            'rule_note_lt' => [
                'Į VDU neįtraukiamas užmokestis už nedirbtą laiką (atostogos, mamadienis/tėvadienis, nedarbingumas ir pan.), o skaičiuojamos tik faktiškai dirbtos dienos.',
                'Į vidutinį darbo užmokestį neįtraukiamas užmokestis už nedirbtą laiką (atostogos, mamadienis/tėvadienis, nedarbingumas ir pan.), o skaičiuojamos tik faktiškai dirbtos dienos.',
            ],
        ];

        foreach ($replacements as $field => [$from, $to]) {
            if (($fields[$field] ?? null) === $from) {
                $fields[$field] = $to;
            }
        }

        if (! array_key_exists('average_wage_lt', $fields)) {
            $fields['average_wage_lt'] = 'Vidutinis darbo užmokestis';
        }
        if (! array_key_exists('average_wage_en', $fields)) {
            $fields['average_wage_en'] = 'Average wage';
        }

        $template->forceFill([
            'name' => 'Leave pay / average wage calculation',
            'description' => 'Titles, section headings and legal note on the average wage calculation PDF.',
            'fields' => $fields,
        ])->save();
    }

    public function down(): void
    {
        // Template wording stays on the average-wage labels.
    }
};
