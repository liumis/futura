<?php

namespace App\Services;

use App\Enums\EmployeeStatus;
use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\LtHoliday;
use Illuminate\Support\Carbon;

/**
 * Annual leave balance and the yearly continuous 10-working-day reminder.
 *
 * Entitlement is 20 working days for every leave year that has started
 * (contract anniversary to the day before the next). Used days are confirmed
 * annual leave on weekdays that are not Lithuanian public holidays.
 * The calendar-year requirement is met only when at least one confirmed annual
 * leave block in that year contains 10 uninterrupted working days (DK).
 */
final class AnnualLeaveBalance
{
    public const TYPE_NAME = 'Kasmetinės atostogos';

    public const DAYS_PER_LEAVE_YEAR = 20;

    public const MINIMUM_DAYS_PER_CALENDAR_YEAR = 10;

    /**
     * @var array<string, true>|null
     */
    private static ?array $holidayDates = null;

    public static function flush(): void
    {
        self::$holidayDates = null;
    }

    /**
     * @return array{
     *     ok: bool,
     *     as_of: string,
     *     entitlement_days: int,
     *     used_days: int,
     *     remaining_days: int,
     *     leave_years: int,
     *     calendar_year: int,
     *     used_this_calendar_year: int,
     *     longest_uninterrupted_this_year: int,
     *     year_requirement_met: bool
     * }
     */
    public static function for(Employee $employee, Carbon|string|null $asOf = null): array
    {
        $asOfDate = ($asOf instanceof Carbon ? $asOf->copy() : Carbon::parse($asOf ?? 'today'))->startOfDay();
        $empty = [
            'ok' => false,
            'as_of' => $asOfDate->toDateString(),
            'entitlement_days' => 0,
            'used_days' => 0,
            'remaining_days' => 0,
            'leave_years' => 0,
            'calendar_year' => $asOfDate->year,
            'used_this_calendar_year' => 0,
            'longest_uninterrupted_this_year' => 0,
            'year_requirement_met' => false,
        ];

        $start = $employee->contract_start_date;
        if ($start === null) {
            return $empty;
        }

        $startDate = Carbon::parse($start)->startOfDay();
        $limit = $asOfDate->copy();
        if ($employee->contract_end_date !== null) {
            $end = Carbon::parse($employee->contract_end_date)->startOfDay();
            if ($end->lt($limit)) {
                $limit = $end;
            }
        }

        $leaveYears = 0;
        if ($startDate->lte($limit)) {
            $cursor = $startDate->copy();
            while ($cursor->lte($limit)) {
                $leaveYears++;
                $cursor->addYear();
            }
        }

        $entitlement = $leaveYears * self::DAYS_PER_LEAVE_YEAR;
        $used = 0;
        $usedThisYear = 0;
        $longestUninterrupted = 0;
        $yearStart = $asOfDate->copy()->startOfYear();
        $yearEnd = $asOfDate->copy()->endOfYear()->startOfDay();

        foreach (self::annualLeaves($employee) as $leave) {
            $from = Carbon::parse($leave->date_from)->startOfDay();
            $to = Carbon::parse($leave->date_to)->startOfDay();
            $used += self::workingDays($from, $to);

            $yearFrom = $from->greaterThan($yearStart) ? $from->copy() : $yearStart->copy();
            $yearTo = $to->lessThan($yearEnd) ? $to->copy() : $yearEnd->copy();
            $blockInYear = self::workingDays($yearFrom, $yearTo);
            $usedThisYear += $blockInYear;
            $longestUninterrupted = max($longestUninterrupted, $blockInYear);
        }

        return [
            'ok' => true,
            'as_of' => $asOfDate->toDateString(),
            'entitlement_days' => $entitlement,
            'used_days' => $used,
            'remaining_days' => $entitlement - $used,
            'leave_years' => $leaveYears,
            'calendar_year' => $asOfDate->year,
            'used_this_calendar_year' => $usedThisYear,
            'longest_uninterrupted_this_year' => $longestUninterrupted,
            'year_requirement_met' => $longestUninterrupted >= self::MINIMUM_DAYS_PER_CALENDAR_YEAR,
        ];
    }

    public static function shouldWarn(Employee $employee, Carbon|string|null $asOf = null): bool
    {
        if (($employee->status ?? EmployeeStatus::Active) !== EmployeeStatus::Active) {
            return false;
        }

        $balance = self::for($employee, $asOf);

        return $balance['ok'] && ! $balance['year_requirement_met'];
    }

    public static function summary(Employee $employee, Carbon|string|null $asOf = null): string
    {
        $asOfDate = ($asOf instanceof Carbon ? $asOf->copy() : Carbon::parse($asOf ?? 'today'))->startOfDay();
        $accrued = AnnualLeaveCalculator::calculate($employee, $asOfDate);

        if (! $accrued['ok']) {
            return (string) ($accrued['message']
                ?? 'Set the contract start date to calculate annual leave.');
        }

        $text = self::formatDays((float) $accrued['available_days']).' working days left ('
            .self::formatDays((float) $accrued['used_days']).' used of '
            .self::formatDays((float) $accrued['accrued_days']).' accrued).';

        $balance = self::for($employee, $asOfDate);

        if (self::shouldWarn($employee, $asOfDate)) {
            $text .= ' This year no continuous '
                .self::MINIMUM_DAYS_PER_CALENDAR_YEAR.'-working-day annual leave yet'
                .' (longest block '.$balance['longest_uninterrupted_this_year'].' d.).';
        } elseif ($balance['ok'] && $balance['year_requirement_met']) {
            $text .= ' This year continuous '
                .self::MINIMUM_DAYS_PER_CALENDAR_YEAR.'-working-day annual leave taken'
                .' (longest block '.$balance['longest_uninterrupted_this_year'].' d.).';
        }

        return $text;
    }

    private static function formatDays(float $days): string
    {
        $rounded = round($days, 2);

        if (abs($rounded - round($rounded)) < 0.001) {
            return (string) (int) round($rounded);
        }

        return number_format($rounded, 2, '.', '');
    }

    public static function thisYearRequirementTooltip(Employee $employee, Carbon|string|null $asOf = null): string
    {
        $balance = self::for($employee, $asOf);
        $year = $balance['calendar_year'];
        $needed = self::MINIMUM_DAYS_PER_CALENDAR_YEAR;

        if (! $balance['ok']) {
            return 'Set the contract start date to check the '.$year.' continuous '.$needed.'-working-day annual leave requirement.';
        }

        if ($balance['year_requirement_met']) {
            return 'Yes — in '.$year.' there is at least one uninterrupted annual leave block of '
                .$needed.' working days (longest: '.$balance['longest_uninterrupted_this_year']
                .' d., total used this year: '.$balance['used_this_calendar_year'].' d.).';
        }

        return 'No — in '.$year.' there is not yet an uninterrupted annual leave block of '
            .$needed.' working days (longest: '.$balance['longest_uninterrupted_this_year']
            .' d., total used this year: '.$balance['used_this_calendar_year'].' d.).';
    }

    /**
     * Unused annual leave to compensate on the termination date.
     *
     * Each finished leave year earns 20 working days. The unfinished year earns
     * 20 × calendar days worked ÷ calendar days in that leave year. Confirmed
     * annual leave on working days up to the termination date is subtracted.
     * Public holidays inside a leave are not used days.
     *
     * @return array{
     *     ok: bool,
     *     as_of: string,
     *     accrued_days: float,
     *     used_days: float,
     *     unused_days: float
     * }
     */
    public static function unusedAtTermination(Employee $employee, Carbon|string|null $asOf = null): array
    {
        $asOfDate = ($asOf instanceof Carbon ? $asOf->copy() : Carbon::parse($asOf ?? 'today'))->startOfDay();
        $empty = [
            'ok' => false,
            'as_of' => $asOfDate->toDateString(),
            'accrued_days' => 0.0,
            'used_days' => 0.0,
            'unused_days' => 0.0,
        ];

        $startDate = self::employmentStart($employee);
        if (! $startDate instanceof Carbon || $asOfDate->lt($startDate)) {
            return $empty;
        }

        $accrued = 0.0;
        $cursor = $startDate->copy();
        while ($cursor->lte($asOfDate)) {
            $yearEnd = $cursor->copy()->addYear()->subDay();
            if ($asOfDate->gte($yearEnd)) {
                $accrued += self::DAYS_PER_LEAVE_YEAR;
                $cursor = $yearEnd->copy()->addDay();

                continue;
            }

            $yearLength = self::inclusiveDays($cursor, $yearEnd);
            $worked = self::inclusiveDays($cursor, $asOfDate);
            if ($yearLength > 0) {
                $accrued += ($worked / $yearLength) * self::DAYS_PER_LEAVE_YEAR;
            }
            break;
        }

        $accrued = round($accrued, 2);
        $used = 0.0;
        foreach (self::annualLeaves($employee) as $leave) {
            $from = Carbon::parse($leave->date_from)->startOfDay();
            $to = Carbon::parse($leave->date_to)->startOfDay();
            if ($to->gt($asOfDate)) {
                $to = $asOfDate->copy();
            }
            $used += self::workingDays($from, $to);
        }

        return [
            'ok' => true,
            'as_of' => $asOfDate->toDateString(),
            'accrued_days' => $accrued,
            'used_days' => $used,
            'unused_days' => round($accrued - $used, 2),
        ];
    }

    public static function formatUnusedDays(float $unused, float $accrued, float $used): string
    {
        return number_format($unused, 2, '.', '').' working days ('
            .number_format($accrued, 2, '.', '').' accrued, '
            .number_format($used, 2, '.', '').' used).';
    }

    private static function employmentStart(Employee $employee): ?Carbon
    {
        if ($employee->contract_start_date !== null) {
            return Carbon::parse($employee->contract_start_date)->startOfDay();
        }

        $date = $employee->employeeContracts()
            ->where('status', '!=', 'draft')
            ->whereNotNull('effective_date_from')
            ->orderBy('effective_date_from')
            ->value('effective_date_from');

        return filled($date) ? Carbon::parse((string) $date)->startOfDay() : null;
    }

    private static function inclusiveDays(Carbon $from, Carbon $to): int
    {
        if ($to->lt($from)) {
            return 0;
        }

        return (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
    }

    /**
     * @return list<LeaveRequest>
     */
    private static function annualLeaves(Employee $employee): array
    {
        $leaves = $employee->relationLoaded('leaveRequests')
            ? $employee->leaveRequests
            : $employee->leaveRequests()->with('leaveRequestType')->get();

        $annual = [];
        foreach ($leaves as $leave) {
            if (! $leave instanceof LeaveRequest) {
                continue;
            }

            $type = $leave->leaveRequestType;
            if ($leave->status !== LeaveRequestStatus::Confirmed || ! $type instanceof LeaveRequestType || ! self::isAnnualType($type)) {
                continue;
            }

            $annual[] = $leave;
        }

        return $annual;
    }

    public static function isAnnualType(?LeaveRequestType $type): bool
    {
        if (! $type instanceof LeaveRequestType) {
            return false;
        }

        return $type->timesheet_code === 'A' || $type->name === self::TYPE_NAME;
    }

    public static function countWorkingDays(Carbon $from, Carbon $to): int
    {
        return self::workingDays($from->copy()->startOfDay(), $to->copy()->startOfDay());
    }

    private static function workingDays(Carbon $from, Carbon $to): int
    {
        if ($to->lt($from)) {
            return 0;
        }

        $holidays = self::holidayDates();
        $days = 0;
        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            if ($day->isWeekend() || isset($holidays[$day->toDateString()])) {
                continue;
            }

            $days++;
        }

        return $days;
    }

    /**
     * @return array<string, true>
     */
    private static function holidayDates(): array
    {
        if (self::$holidayDates !== null) {
            return self::$holidayDates;
        }

        $dates = LtHoliday::datesBetween(
            Carbon::create(2015, 1, 1)->startOfDay(),
            Carbon::today()->addYear()->endOfYear(),
        );

        self::$holidayDates = [];
        foreach (array_keys($dates) as $date) {
            self::$holidayDates[$date] = true;
        }

        return self::$holidayDates;
    }
}
