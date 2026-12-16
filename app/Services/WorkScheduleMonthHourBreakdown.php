<?php

namespace App\Services;

use App\Enums\BusinessTripRequestStatus;
use App\Enums\LeaveRequestStatus;
use App\Models\BusinessTripRequest;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Hour buckets for a work-schedule month: vacation / sick / kids / trips,
 * plus attendance actuals that only subtract vacation and sick leave
 * (business trips and parental days stay as worked time).
 */
final class WorkScheduleMonthHourBreakdown
{
    public const KIND_VACATION = 'vacation';

    public const KIND_SICK = 'sick';

    public const KIND_KIDS = 'kids';

    public const KIND_TRIP = 'trip';

    /**
     * @var array<string, Collection<int, LeaveRequest>>
     */
    private static array $leaveCache = [];

    /**
     * @var array<string, Collection<int, BusinessTripRequest>>
     */
    private static array $tripCache = [];

    /**
     * @return array{
     *     vacation_hours: float,
     *     sick_hours: float,
     *     kids_hours: float,
     *     business_trip_hours: float,
     *     attendance_actual_hours: float,
     *     payroll_actual_hours: float,
     *     raw_actual_hours: float,
     * }
     */
    public static function for(WorkSchedule $schedule): array
    {
        $monthStart = Carbon::create($schedule->year, $schedule->month, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->startOfDay();

        $entries = $schedule->relationLoaded('entries')
            ? $schedule->entries
            : $schedule->entries()->get();

        $leaves = self::leavesFor((int) $schedule->employee_id, $monthStart, $monthEnd);
        $trips = self::tripsFor((int) $schedule->employee_id, $monthStart, $monthEnd);

        $vacation = 0.0;
        $sick = 0.0;
        $kids = 0.0;
        $tripHours = 0.0;
        $rawActual = 0.0;
        $attendanceActual = 0.0;
        $payrollActual = 0.0;

        foreach ($entries as $entry) {
            if (! $entry instanceof WorkScheduleEntry) {
                continue;
            }

            $plan = (float) $entry->hours;
            $actual = (float) $entry->actual_hours;
            $rawActual += $actual;

            if ((bool) $entry->is_not_working_day || $plan <= 0) {
                $attendanceActual += $actual;
                $payrollActual += $actual;

                continue;
            }

            $date = Carbon::parse($entry->work_date)->startOfDay();
            $kind = self::kindForDate($date, $leaves, $trips);

            match ($kind) {
                self::KIND_VACATION => $vacation += $plan,
                self::KIND_SICK => $sick += $plan,
                self::KIND_KIDS => $kids += $plan,
                self::KIND_TRIP => $tripHours += $plan,
                default => null,
            };

            // List actuals: only vacation + sick reduce. Trips / kids keep plan when actual was cleared.
            if ($kind === self::KIND_VACATION || $kind === self::KIND_SICK) {
                $attendanceActual += $actual;
            } elseif ($kind === self::KIND_TRIP || $kind === self::KIND_KIDS) {
                $attendanceActual += $actual > 0 ? $actual : $plan;
            } else {
                $attendanceActual += $actual;
            }

            // Payroll: restore trips only — kids stay unworked so average-wage leave pay is not doubled.
            if ($kind === self::KIND_TRIP) {
                $payrollActual += $actual > 0 ? $actual : $plan;
            } else {
                $payrollActual += $actual;
            }
        }

        return [
            'vacation_hours' => round($vacation, 2),
            'sick_hours' => round($sick, 2),
            'kids_hours' => round($kids, 2),
            'business_trip_hours' => round($tripHours, 2),
            'attendance_actual_hours' => round($attendanceActual, 2),
            'payroll_actual_hours' => round($payrollActual, 2),
            'raw_actual_hours' => round($rawActual, 2),
        ];
    }

    public static function clearCache(): void
    {
        self::$leaveCache = [];
        self::$tripCache = [];
    }

    /**
     * @param  Collection<int, LeaveRequest>  $leaves
     * @param  Collection<int, BusinessTripRequest>  $trips
     */
    protected static function kindForDate(Carbon $date, Collection $leaves, Collection $trips): ?string
    {
        foreach ($leaves as $leave) {
            if ($date->lt(Carbon::parse($leave->date_from)->startOfDay()) || $date->gt(Carbon::parse($leave->date_to)->startOfDay())) {
                continue;
            }

            $type = $leave->leaveRequestType;
            $name = $type instanceof LeaveRequestType ? (string) $type->name : '';

            if ($name === AnnualLeaveCalculator::ANNUAL_LEAVE_TYPE_NAME) {
                return self::KIND_VACATION;
            }

            if (in_array($name, AbsenceCalendarPeriodSummary::SICK_LEAVE_TYPE_NAMES, true)) {
                return self::KIND_SICK;
            }

            if ($name === ParentalLeaveCalculator::TYPE_NAME) {
                return self::KIND_KIDS;
            }

            if ($name === 'Komandiruotė') {
                return self::KIND_TRIP;
            }
        }

        foreach ($trips as $trip) {
            if ($trip->date_from === null || $trip->date_to === null) {
                continue;
            }

            if ($date->lt(Carbon::parse($trip->date_from)->startOfDay()) || $date->gt(Carbon::parse($trip->date_to)->startOfDay())) {
                continue;
            }

            return self::KIND_TRIP;
        }

        return null;
    }

    /**
     * @return Collection<int, LeaveRequest>
     */
    protected static function leavesFor(int $employeeId, Carbon $from, Carbon $to): Collection
    {
        $key = $employeeId.':'.$from->toDateString().':'.$to->toDateString();

        return self::$leaveCache[$key] ??= LeaveRequest::query()
            ->with('leaveRequestType')
            ->where('employee_id', $employeeId)
            ->whereIn('status', [
                LeaveRequestStatus::Confirmed->value,
                LeaveRequestStatus::CancellationPending->value,
            ])
            ->whereDate('date_from', '<=', $to->toDateString())
            ->whereDate('date_to', '>=', $from->toDateString())
            ->get();
    }

    /**
     * @return Collection<int, BusinessTripRequest>
     */
    protected static function tripsFor(int $employeeId, Carbon $from, Carbon $to): Collection
    {
        $key = $employeeId.':'.$from->toDateString().':'.$to->toDateString();

        return self::$tripCache[$key] ??= BusinessTripRequest::query()
            ->where('employee_id', $employeeId)
            ->where('status', '!=', BusinessTripRequestStatus::Canceled->value)
            ->whereDate('date_from', '<=', $to->toDateString())
            ->whereDate('date_to', '>=', $from->toDateString())
            ->get();
    }
}
