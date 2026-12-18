<?php

namespace App\Enums;

enum LeavePaymentTiming: string
{
    case WithSalary = 'with_salary';
    case BeforeLeave = 'before_leave';

    public function label(): string
    {
        return match ($this) {
            self::WithSalary => 'With salary',
            self::BeforeLeave => 'Before leave',
        };
    }

    public function labelLt(): string
    {
        return match ($this) {
            self::WithSalary => 'Su darbo užmokesčiu',
            self::BeforeLeave => 'Prieš atostogas',
        };
    }

    public function requestSentenceLt(?string $monthGenitive = null): string
    {
        return match ($this) {
            self::WithSalary => $monthGenitive !== null && $monthGenitive !== ''
                ? 'Atostoginius, prašau išmokėti kartu su '.$monthGenitive.' mėn. atlyginimu.'
                : 'Atostoginius, prašau išmokėti kartu su atlyginimu.',
            self::BeforeLeave => 'Atostoginius, prašau išmokėti prieš atostogas.',
        };
    }

    public function requestSentenceEn(?string $monthName = null): string
    {
        return match ($this) {
            self::WithSalary => $monthName !== null && $monthName !== ''
                ? 'Please pay the holiday pay together with the '.$monthName.' salary.'
                : 'Please pay the holiday pay together with the salary.',
            self::BeforeLeave => 'Please pay the holiday pay before the leave starts.',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::WithSalary->value => self::WithSalary->label(),
            self::BeforeLeave->value => self::BeforeLeave->label(),
        ];
    }
}
