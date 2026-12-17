<?php

namespace App\Enums;

enum LeavePaymentTiming: string
{
    case BeforeLeave = 'before_leave';
    case WithSalary = 'with_salary';

    public function label(): string
    {
        return match ($this) {
            self::BeforeLeave => 'Before leave',
            self::WithSalary => 'With salary',
        };
    }

    public function labelLt(): string
    {
        return match ($this) {
            self::BeforeLeave => 'Prieš atostogas',
            self::WithSalary => 'Su darbo užmokesčiu',
        };
    }

    public function requestSentenceLt(): string
    {
        return match ($this) {
            self::BeforeLeave => 'Atostoginius prašau išmokėti prieš atostogas.',
            self::WithSalary => 'Atostoginius prašau išmokėti kartu su darbo užmokesčiu.',
        };
    }

    public function requestSentenceEn(): string
    {
        return match ($this) {
            self::BeforeLeave => 'Please pay the leave allowance before the leave starts.',
            self::WithSalary => 'Please pay the leave allowance together with salary.',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $case): array => [$case->value => $case->label()])
            ->all();
    }
}
