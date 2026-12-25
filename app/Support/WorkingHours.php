<?php

namespace App\Support;

use App\Models\LtHoliday;
use App\Services\DraftOrderReminder;
use Illuminate\Support\Carbon;

final class WorkingHours
{
    public static function timezone(): string
    {
        return (string) config('app.display_timezone', 'Europe/Vilnius');
    }

    public static function add(Carbon $from, int $hours): Carbon
    {
        $cursor = $from->copy()->timezone(self::timezone());
        $remaining = max(0, $hours) * 3600;

        if ($remaining === 0) {
            return $cursor;
        }

        if (! DraftOrderReminder::isWorkingDay($cursor)) {
            $cursor = self::nextWorkingDayStart($cursor);
        }

        while ($remaining > 0) {
            if (! DraftOrderReminder::isWorkingDay($cursor)) {
                $cursor = self::nextWorkingDayStart($cursor);

                continue;
            }

            $nextMidnight = $cursor->copy()->addDay()->startOfDay();
            $secondsLeftToday = $cursor->diffInSeconds($nextMidnight);

            if ($secondsLeftToday >= $remaining) {
                return $cursor->addSeconds($remaining);
            }

            $remaining -= $secondsLeftToday;
            $cursor = $nextMidnight;
        }

        return $cursor;
    }

    public static function isWorkingDay(Carbon $date): bool
    {
        return DraftOrderReminder::isWorkingDay($date->copy()->timezone(self::timezone()));
    }

    private static function nextWorkingDayStart(Carbon $date): Carbon
    {
        $cursor = $date->copy()->timezone(self::timezone())->addDay()->startOfDay();

        while (! DraftOrderReminder::isWorkingDay($cursor) || LtHoliday::isHoliday($cursor)) {
            $cursor->addDay();
        }

        return $cursor;
    }
}
