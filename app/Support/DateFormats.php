<?php

namespace App\Support;

final class DateFormats
{
    public const DATE = 'Y-m-d';

    public const MONTH = 'Y-m';

    public const DATETIME = 'Y-m-d H:i:s';

    public const TIME = 'H:i:s';

    public static function month(\DateTimeInterface|string|null $date): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        return \Illuminate\Support\Carbon::parse($date)->format(self::MONTH);
    }

    /**
     * Arrival day as month abbreviation + day, e.g. NOV18.
     */
    public static function arrival(\DateTimeInterface|string|null $date): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        return strtoupper(\Illuminate\Support\Carbon::parse($date)->format('Mj'));
    }
}
