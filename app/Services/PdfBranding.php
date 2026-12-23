<?php

namespace App\Services;

use App\Models\CompanySetting;

/**
 * Shared logo and company identity for generated PDFs.
 */
final class PdfBranding
{
    /**
     * @return array{
     *     logoDataUri: ?string,
     *     brandCompanyName: string,
     *     brandCompanyId: string,
     *     brandCompanyAddress: string,
     *     brandCompanyEmail: string,
     *     brandCompanyPhone: string,
     *     brandCompanyWebsite: string
     * }
     */
    public static function data(): array
    {
        $company = CompanySetting::instance();

        return [
            'logoDataUri' => self::logoDataUri(),
            'brandCompanyName' => trim((string) ($company->company_name ?? '')) ?: 'Futura Textiles',
            'brandCompanyId' => trim((string) ($company->company_id ?? '')),
            'brandCompanyAddress' => trim(preg_replace('/\s+/u', ' ', (string) ($company->company_address ?? '')) ?? ''),
            'brandCompanyEmail' => trim((string) ($company->company_email ?? '')),
            'brandCompanyPhone' => trim((string) ($company->company_phone ?? '')),
            'brandCompanyWebsite' => self::website(trim((string) ($company->company_email ?? ''))),
        ];
    }

    public static function website(string $email): string
    {
        $at = strrpos($email, '@');
        $domain = $at === false ? '' : strtolower(substr($email, $at + 1));

        if ($domain === '') {
            return 'www.futuratextiles.eu';
        }

        return str_starts_with($domain, 'www.') ? $domain : 'www.'.$domain;
    }

    public static function logoDataUri(): ?string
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
        if ($contents === false) {
            return null;
        }

        return 'data:image/svg+xml;base64,'.base64_encode($contents);
    }
}
