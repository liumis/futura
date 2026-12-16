<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\MailTemplate;

/**
 * Default subject/body for atsiskaitymo lapelis emails (editable Mail template).
 */
final class PayslipEmailTemplate
{
    public const TEMPLATE_NAME = 'Payslip email';

    public const DEFAULT_SUBJECT = 'Atsiskaitymo lapelis / Payslip {period} — {employee_name}';

    public static function ensure(): MailTemplate
    {
        return MailTemplate::query()->firstOrCreate(
            ['name' => self::TEMPLATE_NAME],
            [
                'subject' => self::DEFAULT_SUBJECT,
                'from_name' => null,
                'text' => self::defaultBody(),
            ],
        );
    }

    public static function defaultBody(): string
    {
        return implode("\n", [
            'Sveiki{name_suffix},',
            '',
            'Siunčiame Jūsų atsiskaitymo lapelį{lt_period} (LT / EN).',
            '',
            'Pagarbiai,',
            '{company_name}',
            '',
            '---',
            '',
            'Hello{name_suffix},',
            '',
            'Please find attached your payslip{en_period} (LT / EN).',
            '',
            'Kind regards,',
            '{company_name}',
        ]);
    }

    /**
     * @return array{subject: string, body: string}
     */
    public static function render(string $employeeName, string $period): array
    {
        $template = self::ensure();
        $vars = self::variables($employeeName, $period);

        return [
            'subject' => self::replace(trim((string) ($template->subject ?: self::DEFAULT_SUBJECT)), $vars),
            'body' => self::replace(trim((string) ($template->text ?: self::defaultBody())), $vars),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function variables(string $employeeName, string $period): array
    {
        $companyName = trim((string) (CompanySetting::instance()->company_name ?? '')) ?: 'Futura';
        $displayName = $employeeName !== '' && $employeeName !== 'employee' ? $employeeName : '';

        return [
            '{employee_name}' => $displayName !== '' ? $displayName : 'employee',
            '{period}' => $period,
            '{company_name}' => $companyName,
            '{name_suffix}' => $displayName !== '' ? ', '.$displayName : '',
            '{lt_period}' => $period !== '' ? ' už laikotarpį '.$period : '',
            '{en_period}' => $period !== '' ? ' for '.$period : '',
        ];
    }

    /**
     * @param  array<string, string>  $vars
     */
    private static function replace(string $text, array $vars): string
    {
        return str_replace(array_keys($vars), array_values($vars), $text);
    }
}
