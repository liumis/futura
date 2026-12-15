<?php

namespace App\Services;

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleEntry;
use Illuminate\Support\Carbon;

/**
 * Monthly base pay from the work schedule and confirmed leave already entered.
 *
 * Worked pay is the contract salary scaled by actual / planned hours (short days
 * and days marked not worked). Confirmed leave pay is added back when those
 * days are no longer in the actual hours.
 */
final class MonthlyAttendancePay
{
    /**
     * @return array{
     *     contract_base: float,
     *     worked_pay: float,
     *     holiday: float,
     *     rest_days: float,
     *     sick: float,
     *     base_salary: float,
     *     bonus: float|null,
     *     has_schedule: bool,
     *     planned_hours: float,
     *     actual_hours: float,
     *     planned_working_days: int,
     *     actual_working_days: int,
     *     summary: string
     * }
     */
    public static function forEmployee(Employee $employee, int $year, int $month): array
    {
        $found = EmployeeContract::query()
            ->where('employee_id', $employee->getKey())
            ->validDuringMonth(Carbon::create($year, $month, 1))
            ->orderByDesc('effective_date_from')
            ->orderByDesc('id')
            ->first();
        $contract = $found instanceof EmployeeContract ? $found : null;

        $contractBase = $contract instanceof EmployeeContract
            ? round((float) $contract->base_salary, 2)
            : 0.0;
        $bonus = $contract instanceof EmployeeContract
            && $contract->default_bonus !== null
            && (float) $contract->default_bonus > 0
            ? round((float) $contract->default_bonus, 2)
            : null;

        $schedule = WorkSchedule::monthSummaryForEmployee((int) $employee->getKey(), $year, $month);
        $hasSchedule = $schedule['has_schedule'] && $schedule['planned_hours'] > 0;

        $worked = $hasSchedule
            ? WorkSchedule::prorateSalary($contractBase, $schedule['planned_hours'], $schedule['actual_hours'])
            : $contractBase;

        $leave = $hasSchedule
            ? self::leavePay($employee, $year, $month)
            : ['holiday' => 0.0, 'rest_days' => 0.0, 'sick' => 0.0];

        $base = round($worked + $leave['holiday'] + $leave['rest_days'] + $leave['sick'], 2);

        return [
            'contract_base' => $contractBase,
            'worked_pay' => $worked,
            'holiday' => $leave['holiday'],
            'rest_days' => $leave['rest_days'],
            'sick' => $leave['sick'],
            'base_salary' => $base,
            'bonus' => $bonus,
            'has_schedule' => $schedule['has_schedule'],
            'planned_hours' => $schedule['planned_hours'],
            'actual_hours' => $schedule['actual_hours'],
            'planned_working_days' => $schedule['planned_working_days'],
            'actual_working_days' => $schedule['actual_working_days'],
            'summary' => self::summary($schedule, $hasSchedule, $worked, $leave, $base, $contractBase),
        ];
    }

    /**
     * @param  array{has_schedule: bool, planned_hours: float, actual_hours: float, planned_working_days: int, actual_working_days: int}  $schedule
     * @param  array{holiday: float, rest_days: float, sick: float}  $leave
     */
    private static function summary(
        array $schedule,
        bool $hasSchedule,
        float $worked,
        array $leave,
        float $base,
        float $contractBase,
    ): string {
        if (! $hasSchedule) {
            return 'No work schedule for this month — contract salary '
                .number_format($contractBase, 2, '.', '');
        }

        $parts = [
            $schedule['actual_working_days'].'/'.$schedule['planned_working_days'].' working days ('
                .number_format($schedule['actual_hours'], 2, '.', '').'/'
                .number_format($schedule['planned_hours'], 2, '.', '').' h)',
            'salary '.number_format($worked, 2, '.', ''),
        ];

        if ($leave['holiday'] > 0) {
            $parts[] = 'holiday '.number_format($leave['holiday'], 2, '.', '');
        }
        if ($leave['rest_days'] > 0) {
            $parts[] = 'extra days off '.number_format($leave['rest_days'], 2, '.', '');
        }
        if ($leave['sick'] > 0) {
            $parts[] = 'sick '.number_format($leave['sick'], 2, '.', '');
        }

        $parts[] = 'base '.number_format($base, 2, '.', '');

        return implode(', ', $parts);
    }

    /**
     * @return array{holiday: float, rest_days: float, sick: float}
     */
    private static function leavePay(Employee $employee, int $year, int $month): array
    {
        $totals = ['holiday' => 0.0, 'rest_days' => 0.0, 'sick' => 0.0];

        $leaves = LeaveRequest::query()
            ->with('leaveRequestType')
            ->where('employee_id', $employee->getKey())
            ->where('status', LeaveRequestStatus::Confirmed)
            ->whereYear('date_from', $year)
            ->whereMonth('date_from', $month)
            ->get();

        foreach ($leaves as $leave) {
            if (! $leave instanceof LeaveRequest) {
                continue;
            }

            $bucket = self::bucket($leave);
            if ($bucket === null) {
                continue;
            }

            $gross = self::leaveGross($employee, $leave);
            if ($gross <= 0) {
                continue;
            }

            $totals[$bucket] = round($totals[$bucket] + ($gross * self::unworkedFraction($employee, $leave)), 2);
        }

        return $totals;
    }

    private static function bucket(LeaveRequest $leave): ?string
    {
        $type = $leave->leaveRequestType;
        $name = $type instanceof LeaveRequestType ? mb_strtolower((string) $type->name) : '';

        return match (true) {
            str_contains($name, 'mamadien'), str_contains($name, 'tėvadien'), str_contains($name, 'poilsio') => 'rest_days',
            str_contains($name, 'nedarbing'), str_contains($name, 'liga') => 'sick',
            str_contains($name, 'kasmetin') => 'holiday',
            default => null,
        };
    }

    private static function leaveGross(Employee $employee, LeaveRequest $leave): float
    {
        if ($leave->payment_gross !== null) {
            return round((float) $leave->payment_gross, 2);
        }

        $type = $leave->leaveRequestType;
        if (! $type instanceof LeaveRequestType || ! LithuanianLeavePaymentCalculator::isPaidType($type->name)) {
            return 0.0;
        }

        $result = LithuanianLeavePaymentCalculator::calculate(
            $employee,
            Carbon::parse((string) $leave->date_from),
            Carbon::parse((string) $leave->date_to),
            $type,
        );

        return $result['ok'] ? round((float) $result['gross'], 2) : 0.0;
    }

    /**
     * 1 when the leave days were taken out of actual hours, 0 when they are still paid as worked time.
     */
    private static function unworkedFraction(Employee $employee, LeaveRequest $leave): float
    {
        $entries = WorkScheduleEntry::query()
            ->whereHas('workSchedule', fn ($query) => $query->where('employee_id', $employee->getKey()))
            ->whereDate('work_date', '>=', Carbon::parse((string) $leave->date_from)->toDateString())
            ->whereDate('work_date', '<=', Carbon::parse((string) $leave->date_to)->toDateString())
            ->get(['hours', 'actual_hours']);

        if ($entries->isEmpty()) {
            return 1.0;
        }

        $planned = 0.0;
        $actual = 0.0;

        foreach ($entries as $entry) {
            if (! $entry instanceof WorkScheduleEntry) {
                continue;
            }

            $planned += (float) $entry->hours;
            $actual += (float) $entry->actual_hours;
        }

        if ($planned <= 0) {
            return 1.0;
        }

        return max(0.0, ($planned - $actual) / $planned);
    }
}
