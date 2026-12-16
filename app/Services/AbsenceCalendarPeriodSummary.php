<?php

namespace App\Services;

use App\Enums\BusinessTripRequestStatus;
use App\Enums\LeaveRequestStatus;
use App\Models\BusinessTripRequest;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\WorkScheduleEntry;
use Illuminate\Support\Carbon;

/**
 * Period totals for the Work calendar visible range (month / week / day).
 */
final class AbsenceCalendarPeriodSummary
{
    public const SICK_LEAVE_TYPE_NAMES = [
        'Nedarbingumas',
        'Nedarbingumas ligoniui slaugyti',
    ];

    /**
     * @return array{
     *     period_from: string,
     *     period_to: string,
     *     period_label: string,
     *     worked_days: int,
     *     worked_hours: float,
     *     annual_leave_days: float,
     *     sick_leave_days: float,
     *     business_trip_days: float,
     *     parental_used_days: float,
     *     accrued_leave_available: float|null,
     *     parental_leave_available: float|null,
     * }
     */
    public static function forEmployee(
        Employee $employee,
        Carbon|string $from,
        Carbon|string $to,
        ?string $status = null,
    ): array {
        $periodFrom = ($from instanceof Carbon ? $from->copy() : Carbon::parse((string) $from))->startOfDay();
        $periodTo = ($to instanceof Carbon ? $to->copy() : Carbon::parse((string) $to))->startOfDay();

        if ($periodTo->lt($periodFrom)) {
            [$periodFrom, $periodTo] = [$periodTo, $periodFrom];
        }

        $annualBalance = AnnualLeaveCalculator::calculate($employee, $periodTo);
        $parentalBalance = ParentalLeaveCalculator::calculate($employee, $periodTo);

        return [
            'period_from' => $periodFrom->toDateString(),
            'period_to' => $periodTo->toDateString(),
            'period_label' => self::periodLabel($periodFrom, $periodTo),
            'worked_days' => self::workedDays($employee, $periodFrom, $periodTo),
            'worked_hours' => self::workedHours($employee, $periodFrom, $periodTo),
            'annual_leave_days' => self::leaveWorkingDays(
                $employee,
                $periodFrom,
                $periodTo,
                [AnnualLeaveCalculator::ANNUAL_LEAVE_TYPE_NAME],
                $status,
            ),
            'sick_leave_days' => self::leaveWorkingDays(
                $employee,
                $periodFrom,
                $periodTo,
                self::SICK_LEAVE_TYPE_NAMES,
                $status,
            ),
            'business_trip_days' => self::businessTripWorkingDays($employee, $periodFrom, $periodTo, $status),
            'parental_used_days' => self::leaveWorkingDays(
                $employee,
                $periodFrom,
                $periodTo,
                [ParentalLeaveCalculator::TYPE_NAME],
                $status,
            ),
            'accrued_leave_available' => $annualBalance['ok']
                ? (float) $annualBalance['available_days']
                : null,
            'parental_leave_available' => $parentalBalance['ok']
                ? (float) $parentalBalance['available_days']
                : null,
        ];
    }

    /**
     * @return array{
     *     period_from: string,
     *     period_to: string,
     *     period_label: string,
     *     worked_days: int,
     *     worked_hours: float,
     *     annual_leave_days: float,
     *     sick_leave_days: float,
     *     business_trip_days: float,
     *     parental_used_days: float,
     *     accrued_leave_available: float|null,
     *     parental_leave_available: float|null,
     * }
     */
    public static function empty(Carbon|string $from, Carbon|string $to): array
    {
        $periodFrom = ($from instanceof Carbon ? $from->copy() : Carbon::parse((string) $from))->startOfDay();
        $periodTo = ($to instanceof Carbon ? $to->copy() : Carbon::parse((string) $to))->startOfDay();

        if ($periodTo->lt($periodFrom)) {
            [$periodFrom, $periodTo] = [$periodTo, $periodFrom];
        }

        return [
            'period_from' => $periodFrom->toDateString(),
            'period_to' => $periodTo->toDateString(),
            'period_label' => self::periodLabel($periodFrom, $periodTo),
            'worked_days' => 0,
            'worked_hours' => 0.0,
            'annual_leave_days' => 0.0,
            'sick_leave_days' => 0.0,
            'business_trip_days' => 0.0,
            'parental_used_days' => 0.0,
            'accrued_leave_available' => null,
            'parental_leave_available' => null,
        ];
    }

    protected static function periodLabel(Carbon $from, Carbon $to): string
    {
        if ($from->isSameDay($to)) {
            return $from->toDateString();
        }

        if ($from->isSameMonth($to) && $from->day === 1 && $to->day === $from->daysInMonth) {
            return $from->format('Y-m');
        }

        return $from->toDateString().' – '.$to->toDateString();
    }

    protected static function workedDays(Employee $employee, Carbon $from, Carbon $to): int
    {
        return (int) WorkScheduleEntry::query()
            ->whereHas('workSchedule', fn ($query) => $query->where('employee_id', $employee->getKey()))
            ->whereDate('work_date', '>=', $from->toDateString())
            ->whereDate('work_date', '<=', $to->toDateString())
            ->where('is_not_working_day', false)
            ->where('actual_hours', '>', 0)
            ->count();
    }

    protected static function workedHours(Employee $employee, Carbon $from, Carbon $to): float
    {
        $hours = (float) WorkScheduleEntry::query()
            ->whereHas('workSchedule', fn ($query) => $query->where('employee_id', $employee->getKey()))
            ->whereDate('work_date', '>=', $from->toDateString())
            ->whereDate('work_date', '<=', $to->toDateString())
            ->where('is_not_working_day', false)
            ->sum('actual_hours');

        return round($hours, 2);
    }

    /**
     * @param  list<string>  $typeNames
     */
    protected static function leaveWorkingDays(
        Employee $employee,
        Carbon $from,
        Carbon $to,
        array $typeNames,
        ?string $status,
    ): float {
        $query = LeaveRequest::query()
            ->where('employee_id', $employee->getKey())
            ->whereHas('leaveRequestType', fn ($q) => $q->whereIn('name', $typeNames))
            ->whereDate('date_from', '<=', $to->toDateString())
            ->whereDate('date_to', '>=', $from->toDateString());

        if (filled($status)) {
            $query->where('status', $status);
        } else {
            $query->where('status', '!=', LeaveRequestStatus::Canceled->value);
        }

        $used = 0.0;

        foreach ($query->get(['date_from', 'date_to']) as $leave) {
            $start = Carbon::parse($leave->date_from)->startOfDay()->max($from);
            $end = Carbon::parse($leave->date_to)->startOfDay()->min($to);

            if ($end->lt($start)) {
                continue;
            }

            $used += self::countWeekdays($start, $end);
        }

        return $used;
    }

    protected static function businessTripWorkingDays(
        Employee $employee,
        Carbon $from,
        Carbon $to,
        ?string $status,
    ): float {
        $tripStatuses = collect(BusinessTripRequestStatus::cases())
            ->map(fn (BusinessTripRequestStatus $case): string => $case->value)
            ->all();

        $query = BusinessTripRequest::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('date_from', '<=', $to->toDateString())
            ->whereDate('date_to', '>=', $from->toDateString());

        if (filled($status) && in_array($status, $tripStatuses, true)) {
            $query->where('status', $status);
        } elseif (filled($status)) {
            return 0.0;
        } else {
            $query->where('status', '!=', BusinessTripRequestStatus::Canceled->value);
        }

        $used = 0.0;

        foreach ($query->get(['date_from', 'date_to']) as $trip) {
            if ($trip->date_from === null || $trip->date_to === null) {
                continue;
            }

            $start = Carbon::parse($trip->date_from)->startOfDay()->max($from);
            $end = Carbon::parse($trip->date_to)->startOfDay()->min($to);

            if ($end->lt($start)) {
                continue;
            }

            $used += self::countWeekdays($start, $end);
        }

        return $used;
    }

    protected static function countWeekdays(Carbon $from, Carbon $to): float
    {
        $count = 0;

        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            if ($day->isWeekday()) {
                $count++;
            }
        }

        return (float) $count;
    }
}
