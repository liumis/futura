<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LtHoliday;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleEntry;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

class WorkScheduleGenerator
{
    public const BASE_HOURS_PER_DAY = 8;

    public static function defaultHoursFor(Employee $employee): float
    {
        $percentage = (float) ($employee->working_time_percentage ?? 100);

        return round(self::BASE_HOURS_PER_DAY * $percentage / 100, 2);
    }

    /**
     * Hours for a day that is being marked as a working day.
     * The day before a public holiday is one hour shorter. Weekends are not treated as that holiday.
     */
    public static function workingHoursForDate(Employee $employee, Carbon|string $date): float
    {
        $date = Carbon::parse($date)->startOfDay();
        $holidayDates = LtHoliday::datesBetween($date, $date->copy()->addDay());

        return self::hoursWhenWorking($employee, $date, $holidayDates);
    }

    /**
     * @return list<array{work_date: string, hours: float, actual_hours: float, is_not_working_day: bool}>
     */
    public static function forEmployeeMonth(Employee $employee, int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1)->startOfDay();
        $end = $start->copy()->endOfMonth();
        $holidayDates = LtHoliday::datesBetween($start, $end->copy()->addDay());
        $entries = [];

        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            $dateKey = $date->toDateString();
            $isNotWorkingDay = $date->isWeekend() || array_key_exists($dateKey, $holidayDates);
            $hours = $isNotWorkingDay
                ? 0.0
                : self::hoursWhenWorking($employee, $date, $holidayDates);

            $entries[] = [
                'work_date' => $dateKey,
                'hours' => $hours,
                'actual_hours' => $hours,
                'is_not_working_day' => $isNotWorkingDay,
            ];
        }

        return $entries;
    }

    /**
     * Shorten stored full working days that fall immediately before an LT public holiday.
     * Days already edited away from the normal day length are left as they are.
     */
    public static function shortenStoredDaysBeforeHolidays(): int
    {
        if (! Schema::hasTable('work_schedule_entries') || ! Schema::hasTable('lt_holidays')) {
            return 0;
        }

        $min = WorkScheduleEntry::query()->min('work_date');
        $max = WorkScheduleEntry::query()->max('work_date');

        if ($min === null || $max === null) {
            return 0;
        }

        $holidayDates = LtHoliday::datesBetween(
            Carbon::parse((string) $min)->startOfDay(),
            Carbon::parse((string) $max)->addDay()->startOfDay(),
        );

        $updated = 0;

        WorkScheduleEntry::query()
            ->with('workSchedule.employee')
            ->orderBy('id')
            ->chunkById(200, function ($entries) use ($holidayDates, &$updated): void {
                foreach ($entries as $entry) {
                    if (! $entry instanceof WorkScheduleEntry || $entry->is_not_working_day) {
                        continue;
                    }

                    $schedule = $entry->workSchedule;
                    $employee = $schedule instanceof WorkSchedule ? $schedule->employee : null;
                    $workDate = $entry->work_date;

                    if (! $employee instanceof Employee || ! $workDate instanceof CarbonInterface) {
                        continue;
                    }

                    $date = $workDate->copy()->startOfDay();

                    if ($date->isWeekend() || array_key_exists($date->toDateString(), $holidayDates)) {
                        continue;
                    }

                    if (! array_key_exists($date->copy()->addDay()->toDateString(), $holidayDates)) {
                        continue;
                    }

                    $full = self::defaultHoursFor($employee);
                    $short = self::hoursWhenWorking($employee, $date, $holidayDates);
                    $changes = [];

                    if (self::sameHours((float) $entry->hours, $full)) {
                        $changes['hours'] = $short;
                    }

                    if (self::sameHours((float) $entry->actual_hours, $full)) {
                        $changes['actual_hours'] = $short;
                    }

                    if ($changes === []) {
                        continue;
                    }

                    $entry->update($changes);
                    $updated++;
                }
            });

        return $updated;
    }

    /**
     * Public holidays are days off. Clear a stored working day when it falls on one.
     * Actual hours are cleared only when they still match the plan, so a manually
     * entered different actual stays.
     */
    public static function clearStoredHolidayWorkDays(): int
    {
        if (! Schema::hasTable('work_schedule_entries') || ! Schema::hasTable('lt_holidays')) {
            return 0;
        }

        $min = WorkScheduleEntry::query()->min('work_date');
        $max = WorkScheduleEntry::query()->max('work_date');

        if ($min === null || $max === null) {
            return 0;
        }

        $holidayDates = LtHoliday::datesBetween(
            Carbon::parse((string) $min)->startOfDay(),
            Carbon::parse((string) $max)->startOfDay(),
        );

        $updated = 0;

        WorkScheduleEntry::query()
            ->orderBy('id')
            ->chunkById(200, function ($entries) use ($holidayDates, &$updated): void {
                foreach ($entries as $entry) {
                    if (! $entry instanceof WorkScheduleEntry) {
                        continue;
                    }

                    $workDate = $entry->work_date;

                    if (! $workDate instanceof CarbonInterface) {
                        continue;
                    }

                    $dateKey = $workDate->copy()->startOfDay()->toDateString();

                    if (! array_key_exists($dateKey, $holidayDates)) {
                        continue;
                    }

                    $plan = (float) $entry->hours;
                    $actual = (float) $entry->actual_hours;
                    $changes = [];

                    if ($plan > 0) {
                        $changes['hours'] = 0;
                    }

                    if ($plan > 0 && self::sameHours($actual, $plan)) {
                        $changes['actual_hours'] = 0;
                    }

                    if (! $entry->is_not_working_day) {
                        $changes['is_not_working_day'] = true;
                    }

                    if ($changes === []) {
                        continue;
                    }

                    $entry->update($changes);
                    $updated++;
                }
            });

        return $updated;
    }

    /**
     * @param  array<string, string>  $holidayDates
     */
    private static function hoursWhenWorking(Employee $employee, Carbon $date, array $holidayDates): float
    {
        $hours = self::defaultHoursFor($employee);

        if (array_key_exists($date->copy()->addDay()->toDateString(), $holidayDates)) {
            $hours = max(0.0, round($hours - 1, 2));
        }

        return $hours;
    }

    private static function sameHours(float $left, float $right): bool
    {
        return abs($left - $right) < 0.001;
    }
}
