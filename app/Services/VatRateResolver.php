<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\User;
use App\Models\VatRate;

class VatRateResolver
{
    public static function default(): ?VatRate
    {
        return VatRate::query()
            ->where('classificator', 'PVM1')
            ->first()
            ?? VatRate::query()->whereNotNull('rate')->orderBy('id')->first();
    }

    public static function forUser(?User $user): ?VatRate
    {
        if ($user !== null) {
            $user->loadMissing('vatRate');

            if ($user->vatRate !== null) {
                return $user->vatRate;
            }

            $fromCountry = self::forCustomerCountry($user);
            if ($fromCountry !== null) {
                return $fromCountry;
            }
        }

        return self::default();
    }

    /**
     * LT / domestic → PVM1, export (intra-EU goods) → PVM13.
     */
    public static function forCustomerCountry(?User $user): ?VatRate
    {
        if ($user === null) {
            return null;
        }

        $isExport = (bool) $user->export;
        $country = strtolower(trim((string) ($user->company_country ?? '')));
        if ($country !== '' && in_array($country, ['lithuania', 'lietuva', 'lt'], true)) {
            $isExport = false;
        } elseif ($country !== '') {
            $isExport = true;
        }

        $classificator = $isExport ? 'PVM13' : 'PVM1';

        return VatRate::query()->where('classificator', $classificator)->first();
    }

    public static function forInvoice(Invoice $invoice, ?User $user = null): ?VatRate
    {
        $invoice->loadMissing('vatRate');

        if ($invoice->vatRate !== null) {
            return $invoice->vatRate;
        }

        return self::forUser($user);
    }

    public static function numericRate(?VatRate $vatRate): float
    {
        if ($vatRate === null || $vatRate->rate === null) {
            return 0.0;
        }

        return (float) $vatRate->rate;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    public static function calculateAmounts(float $sumIncVat, ?VatRate $vatRate): array
    {
        $sumIncVat = round($sumIncVat, 2);
        $rate = self::numericRate($vatRate);

        if ($rate > 0) {
            $sumWithoutVat = round($sumIncVat / (1 + ($rate / 100)), 2);
            $vat = round($sumIncVat - $sumWithoutVat, 2);
        } else {
            $sumWithoutVat = $sumIncVat;
            $vat = 0.0;
        }

        return [
            number_format($sumWithoutVat, 2, '.', ''),
            number_format($vat, 2, '.', ''),
            number_format($sumIncVat, 2, '.', ''),
        ];
    }

    /**
     * Build totals from a net (excl. VAT) base — used for order/sales line totals.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function calculateFromNet(float $sumWithoutVat, ?VatRate $vatRate): array
    {
        $sumWithoutVat = round($sumWithoutVat, 2);
        $rate = self::numericRate($vatRate);
        $vat = round($sumWithoutVat * ($rate / 100), 2);
        $sumIncVat = round($sumWithoutVat + $vat, 2);

        return [
            number_format($sumWithoutVat, 2, '.', ''),
            number_format($vat, 2, '.', ''),
            number_format($sumIncVat, 2, '.', ''),
        ];
    }

    public static function optionLabel(VatRate $vatRate): string
    {
        $label = (string) $vatRate->classificator;

        if ($vatRate->rate !== null) {
            return sprintf('%s — %s%%', $label, number_format((float) $vatRate->rate, 2));
        }

        if (filled($vatRate->description)) {
            return sprintf('%s — %s', $label, $vatRate->description);
        }

        return $label;
    }

    public static function displayLabel(?VatRate $vatRate): ?string
    {
        if ($vatRate === null) {
            return null;
        }

        return self::optionLabel($vatRate);
    }

    /**
     * @return list<string>
     */
    public static function legalLines(?VatRate $vatRate): array
    {
        if ($vatRate === null) {
            return [];
        }

        $classificator = (string) $vatRate->classificator;
        $rate = self::numericRate($vatRate);

        if ($classificator === 'PVM25') {
            return [
                'PVM įstatymo 96 str. 7 d. (atvirkštinis apmokestinimas).',
                'Reverse charge — VAT to be accounted for by the recipient.',
            ];
        }

        if ($classificator === 'NEOBJ.' && filled($vatRate->description)) {
            return [(string) $vatRate->description];
        }

        // 0% legal notice only when the rate is actually zero — never for PVM1 21%.
        if ($rate > 0) {
            return [];
        }

        if (in_array($classificator, ['PVM13', 'PVM12', 'PVM14', 'PVM15', 'PVM100', 'PVM48', 'PVM41', 'PVM4'], true) || $rate <= 0) {
            return [
                'PVM įstatymo 49 str. 1 dalį arba ES Direktyvos 2006/112/EB 138 (1) straipsnis 0% tarifas.',
                'Directive 2006/112/EC Article 138 (1) VAT 0% (reverse charge)',
            ];
        }

        return [];
    }
}
