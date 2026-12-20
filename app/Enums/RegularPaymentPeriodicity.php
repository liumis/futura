<?php

namespace App\Enums;

use Illuminate\Support\Carbon;

enum RegularPaymentPeriodicity: string
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Once a month',
            self::Yearly => 'Once a year',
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

    public function advance(Carbon $date): Carbon
    {
        return match ($this) {
            self::Monthly => $date->copy()->addMonthNoOverflow(),
            self::Yearly => $date->copy()->addYearNoOverflow(),
        };
    }

    public function periodKey(Carbon $date): string
    {
        return match ($this) {
            self::Monthly => $date->format('Y-m'),
            self::Yearly => $date->format('Y'),
        };
    }
}
