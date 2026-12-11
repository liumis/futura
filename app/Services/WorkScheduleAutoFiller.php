<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\LtHoliday;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleEntry;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class WorkScheduleAutoFiller
{
    public const HISTORY_START = '2026-04-01';

    /**
     * @param  list<int>|null  $employeeIds
     * @return array{
     *     schedules_created: int,
     *     entries_created: int,
     *     months_touched: int,
     *     employees: int,
     * }
     */
    public static function backfill(
        ?Carbon $from = null,
        ?Carbon $to = null,
        ?array $employeeIds = null,
        bool $onlyEmptyDays = true,
    ): array {
        $from = ($from ?? Carbon::parse(self::HISTORY_START))->copy()->startOfMonth();
        $to = ($to ?? now())->copy()->startOfMonth();

        if ($to->lt($from)) {
            return [
                'schedules_created' => 0,
                'entries_created' => 0,
                'months_touched' => 0,
                'employees' => 0,
            ];
        }

        $employees = self::employeesQuery($employeeIds)->get();
        $schedulesCreated = 0;
        $entriesCreated = 0;
        $monthsTouched = 0;

        foreach ($employees as $employee) {
            for ($cursor = $from->copy(); $cursor->lte($to); $cursor->addMonth()) {
                $result = self::ensureMonth(
                    $employee,
                    (int) $cursor->year,
                    (int) $cursor->month,
                    $onlyEmptyDays,
                );

                $schedulesCreated += $result['schedule_created'] ? 1 : 0;
                $entriesCreated += $result['entries_created'];
                if ($result['schedule_created'] || $result['entries_created'] > 0) {
                    $monthsTouched++;
                }
            }
        }

        return [
            'schedules_created' => $schedulesCreated,
            'entries_created' => $entriesCreated,
            'months_touched' => $monthsTouched,
            'employees' => $employees->count(),
        ];
    }

    /**
     * Ensure a month schedule exists and fill missing days from employee rules.
     * Existing days are left untouched. Holidays never receive working hours.
     *
     * @return array{schedule_created: bool, entries_created: int, schedule_id: int}
     */
    public static function ensureMonth(
        Employee $employee,
        int $year,
        int $month,
        bool $onlyEmptyDays = true,
    ): array {
        $schedule = WorkSchedule::query()->firstOrCreate(
            [
                'employee_id' => $employee->getKey(),
                'year' => $year,
                'month' => $month,
            ],
        );

        $scheduleCreated = $schedule->wasRecentlyCreated;
        $generated = WorkScheduleGenerator::forEmployeeMonth($employee, $year, $month);
        $existingByDate = $schedule->entries()
            ->get()
            ->keyBy(function (mixed $entry): string {
                if (! $entry instanceof WorkScheduleEntry) {
                    return '';
                }

                $workDate = $entry->work_date;
                if ($workDate instanceof CarbonInterface) {
                    return $workDate->toDateString();
                }

                return filled($workDate) ? (string) $workDate : '';
            })
            ->filter(fn (mixed $entry, mixed $key): bool => is_string($key) && $key !== '');

        $holidayDates = LtHoliday::datesBetween(
            Carbon::create($year, $month, 1)->startOfDay(),
            Carbon::create($year, $month, 1)->endOfMonth(),
        );

        $created = 0;

        foreach ($generated as $day) {
            $dateKey = (string) $day['work_date'];
            $existing = $existingByDate->get($dateKey);

            if ($onlyEmptyDays && $existing instanceof WorkScheduleEntry) {
                continue;
            }

            $isHoliday = array_key_exists($dateKey, $holidayDates);
            $isNotWorkingDay = (bool) ($day['is_not_working_day'] ?? false) || $isHoliday;
            // Never put working hours on public holidays.
            $hours = $isHoliday || $isNotWorkingDay ? 0.0 : (float) ($day['hours'] ?? 0);
            $actualHours = $isHoliday || $isNotWorkingDay ? 0.0 : (float) ($day['actual_hours'] ?? $hours);

            if ($existing instanceof WorkScheduleEntry) {
                if ($onlyEmptyDays) {
                    continue;
                }

                $existing->update([
                    'hours' => $hours,
                    'actual_hours' => $actualHours,
                    'is_not_working_day' => $isNotWorkingDay || $isHoliday,
                ]);

                continue;
            }

            $schedule->entries()->create([
                'work_date' => $dateKey,
                'hours' => $hours,
                'actual_hours' => $actualHours,
                'is_not_working_day' => $isNotWorkingDay || $isHoliday,
            ]);
            $created++;
        }

        return [
            'schedule_created' => $scheduleCreated,
            'entries_created' => $created,
            'schedule_id' => (int) $schedule->getKey(),
        ];
    }

    /**
     * @param  list<int>|null  $employeeIds
     * @return \Illuminate\Database\Eloquent\Builder<Employee>
     */
    protected static function employeesQuery(?array $employeeIds = null)
    {
        $query = Employee::query()
            ->where('status', EmployeeStatus::Active)
            ->orderBy('surname')
            ->orderBy('name');

        if ($employeeIds !== null && $employeeIds !== []) {
            $query->whereIn('id', $employeeIds);
        }

        return $query;
    }

    /**
     * @return Collection<int, array{year: int, month: int, label: string}>
     */
    public static function monthRange(?Carbon $from = null, ?Carbon $to = null): Collection
    {
        $from = ($from ?? Carbon::parse(self::HISTORY_START))->copy()->startOfMonth();
        $to = ($to ?? now())->copy()->startOfMonth();
        $months = collect();

        for ($cursor = $from->copy(); $cursor->lte($to); $cursor->addMonth()) {
            $months->push([
                'year' => (int) $cursor->year,
                'month' => (int) $cursor->month,
                'label' => $cursor->format('F Y'),
            ]);
        }

        return $months;
    }
}
