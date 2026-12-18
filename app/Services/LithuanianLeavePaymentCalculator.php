<?php

namespace App\Services;

use App\Enums\EmployeeContractStatus;
use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\EmployeeMonthlyPayment;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\PayrollTaxSetting;
use App\Models\WorkScheduleEntry;
use App\Support\TimesheetCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Lithuanian leave payment (atostoginiai) — average wage (VDU) rules.
 *
 * Period: 3 calendar months before the month leave starts.
 * Daily VDU = includable period earnings / days actually worked.
 * Payment (gross) = daily VDU × working days of the leave.
 *
 * Excluded from the VDU base (LT rules): pay and days for annual leave,
 * mamadienis/tėvadienis, sick leave / care leave, and unpaid leave.
 *
 * @see LR Vyriausybės nutarimas dėl VDU skaičiavimo tvarkos
 */
final class LithuanianLeavePaymentCalculator
{
    /** SADM-style average working days in a month (5-day week). */
    public const AVERAGE_MONTH_WORKING_DAYS = 20.9;

    /**
     * Leave types paid using average wage.
     *
     * @var list<string>
     */
    public const PAID_TYPES = [
        'Kasmetinės atostogos',
        'Tėvadienis / Mamadienis',
    ];

    /**
     * Timesheet codes whose pay/days are excluded from the VDU base.
     *
     * @var list<string>
     */
    public const VDU_EXCLUDED_CODES = [
        'A',  // annual leave
        'MA', // study leave
        'NA', // unpaid leave
        'KA', // creative leave
        'G',  // maternity
        'PV', // childcare leave
        'TA', // paternity
        'L',  // sick
        'N',  // unpaid sick
        'NS', // care sick
        'M',  // mamadienis / parental extra rest
    ];

    /**
     * @return array{
     *     ok: bool,
     *     gross: float,
     *     message: string,
     *     daily_vdu: float,
     *     leave_working_days: int,
     *     period_from: ?string,
     *     period_to: ?string,
     *     period_earnings: float,
     *     period_earnings_raw: float,
     *     period_excluded_pay: float,
     *     period_worked_days: float,
     *     period_excluded_days: float,
     *     source: string,
     *     months: list<array{
     *         year: int,
     *         month: int,
     *         label: string,
     *         gross_raw: float,
     *         excluded_pay: float,
     *         includable_pay: float,
     *         worked_days: float,
     *         excluded_days: float
     *     }>,
     *     exclusions: list<array{
     *         leave_request_id: int|null,
     *         type: string,
     *         date_from: string,
     *         date_to: string,
     *         days: float,
     *         amount: float,
     *         reason: string
     *     }>
     * }
     */
    public static function calculate(
        Employee $employee,
        Carbon|string $dateFrom,
        Carbon|string $dateTo,
        LeaveRequestType|string|null $type = null,
    ): array {
        $from = ($dateFrom instanceof Carbon ? $dateFrom->copy() : Carbon::parse((string) $dateFrom))->startOfDay();
        $to = ($dateTo instanceof Carbon ? $dateTo->copy() : Carbon::parse((string) $dateTo))->startOfDay();

        if ($to->lt($from)) {
            return self::result(
                ok: false,
                gross: 0,
                message: 'Date to must be on or after date from.',
            );
        }

        $typeName = self::typeName($type);

        if ($typeName !== null && ! self::isPaidType($typeName)) {
            return self::result(
                ok: true,
                gross: 0,
                message: 'This leave type is not paid by average wage (payment = 0).',
                leaveWorkingDays: self::countWeekdays($from, $to),
                source: 'unpaid_type',
            );
        }

        $leaveDays = self::countWeekdays($from, $to);

        if ($leaveDays <= 0) {
            return self::result(
                ok: true,
                gross: 0,
                message: 'No working days in the selected leave period.',
                leaveWorkingDays: 0,
                source: 'no_leave_days',
            );
        }

        $periodEnd = $from->copy()->startOfMonth()->subDay()->endOfDay();
        $periodStart = $from->copy()->startOfMonth()->subMonths(3)->startOfDay();

        $breakdown = self::periodBreakdown($employee, $periodStart, $periodEnd);
        $earnings = (float) $breakdown['includable_pay'];
        $workedDays = (float) $breakdown['worked_days'];
        $rawEarnings = (float) $breakdown['gross_raw'];
        $excludedPay = (float) $breakdown['excluded_pay'];
        $excludedDays = (float) $breakdown['excluded_days'];

        $source = 'vdu_payments';
        $daily = 0.0;

        if ($earnings > 0 && $workedDays > 0) {
            $daily = $earnings / $workedDays;
        } else {
            $fallback = self::contractDailyRate($employee, $from);
            if ($fallback === null) {
                return self::result(
                    ok: false,
                    gross: 0,
                    message: 'Not enough payroll data for the 3 months before leave, and no contract base salary to fall back to.',
                    leaveWorkingDays: $leaveDays,
                    periodFrom: $periodStart->toDateString(),
                    periodTo: $periodEnd->toDateString(),
                    periodEarnings: $earnings,
                    periodEarningsRaw: $rawEarnings,
                    periodExcludedPay: $excludedPay,
                    periodWorkedDays: $workedDays,
                    periodExcludedDays: $excludedDays,
                    source: 'insufficient_data',
                    months: $breakdown['months'],
                    exclusions: $breakdown['exclusions'],
                );
            }

            $daily = $fallback;
            $source = $earnings > 0 || $workedDays > 0
                ? 'mixed_fallback_contract'
                : 'contract_fallback';
        }

        $daily = self::applyMinimumDailyRate($daily, $from);
        $gross = round($daily * $leaveDays, 2);

        return self::result(
            ok: true,
            gross: $gross,
            message: sprintf(
                'VDU %s €/day × %d working day(s) = %s € (period %s – %s, includable earnings %s € after excluding %s € leave/sick/mamadienis pay, worked days %s after excluding %s non-worked day(s)).',
                number_format($daily, 2, '.', ''),
                $leaveDays,
                number_format($gross, 2, '.', ''),
                $periodStart->toDateString(),
                $periodEnd->toDateString(),
                number_format($earnings, 2, '.', ''),
                number_format($excludedPay, 2, '.', ''),
                number_format($workedDays, 2, '.', ''),
                number_format($excludedDays, 2, '.', ''),
            ),
            dailyVdu: round($daily, 4),
            leaveWorkingDays: $leaveDays,
            periodFrom: $periodStart->toDateString(),
            periodTo: $periodEnd->toDateString(),
            periodEarnings: round($earnings, 2),
            periodEarningsRaw: round($rawEarnings, 2),
            periodExcludedPay: round($excludedPay, 2),
            periodWorkedDays: round($workedDays, 2),
            periodExcludedDays: round($excludedDays, 2),
            source: $source,
            months: $breakdown['months'],
            exclusions: $breakdown['exclusions'],
        );
    }

    public static function isPaidType(string $typeName): bool
    {
        return in_array($typeName, self::PAID_TYPES, true);
    }

    public static function isExcludedFromVdu(LeaveRequestType|string|null $type): bool
    {
        if ($type instanceof LeaveRequestType) {
            $code = TimesheetCode::normalize($type->timesheet_code);
            if ($code !== null && in_array($code, self::VDU_EXCLUDED_CODES, true)) {
                return true;
            }

            return self::nameLooksExcluded((string) $type->name);
        }

        if (is_string($type) && $type !== '') {
            return self::nameLooksExcluded($type);
        }

        return false;
    }

    protected static function nameLooksExcluded(string $name): bool
    {
        $normalized = mb_strtolower(trim($name));

        return str_contains($normalized, 'kasmetin')
            || str_contains($normalized, 'mamadien')
            || str_contains($normalized, 'tėvadien')
            || str_contains($normalized, 'nedarbing')
            || str_contains($normalized, 'liga')
            || str_contains($normalized, 'neapmokam')
            || str_contains($normalized, 'nemokam')
            || str_contains($normalized, 'atostog');
    }

    protected static function typeName(LeaveRequestType|string|null $type): ?string
    {
        if ($type instanceof LeaveRequestType) {
            return $type->name;
        }

        if (is_string($type) && $type !== '') {
            return $type;
        }

        return null;
    }

    protected static function countWeekdays(Carbon $from, Carbon $to): int
    {
        $count = 0;

        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            if ($day->isWeekday()) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array{
     *     gross_raw: float,
     *     excluded_pay: float,
     *     includable_pay: float,
     *     worked_days: float,
     *     excluded_days: float,
     *     months: list<array{
     *         year: int,
     *         month: int,
     *         label: string,
     *         gross_raw: float,
     *         excluded_pay: float,
     *         includable_pay: float,
     *         worked_days: float,
     *         excluded_days: float
     *     }>,
     *     exclusions: list<array{
     *         leave_request_id: int|null,
     *         type: string,
     *         date_from: string,
     *         date_to: string,
     *         days: float,
     *         amount: float,
     *         reason: string
     *     }>
     * }
     */
    protected static function periodBreakdown(Employee $employee, Carbon $periodStart, Carbon $periodEnd): array
    {
        $excludedLeaves = self::excludedLeavesOverlapping($employee, $periodStart, $periodEnd);
        $excludedDates = self::excludedDateSet($excludedLeaves, $periodStart, $periodEnd);
        $exclusions = self::exclusionRows($excludedLeaves, $periodStart, $periodEnd);

        $months = [];
        $grossRaw = 0.0;
        $excludedPay = 0.0;
        $workedDays = 0.0;
        $excludedDays = 0.0;

        $cursor = $periodStart->copy()->startOfMonth();
        $lastMonth = $periodEnd->copy()->startOfMonth();

        while ($cursor->lte($lastMonth)) {
            $year = (int) $cursor->year;
            $month = (int) $cursor->month;
            $monthStart = $cursor->copy()->startOfMonth()->max($periodStart);
            $monthEnd = $cursor->copy()->endOfMonth()->min($periodEnd);

            $monthGross = self::monthGross($employee, $year, $month, $monthStart, $monthEnd);
            $monthExcludedPay = self::monthExcludedPay($excludedLeaves, $monthStart, $monthEnd);
            $monthIncludable = max(0.0, round($monthGross - $monthExcludedPay, 2));

            [$monthWorked, $monthExcludedDays] = self::monthWorkedDays(
                $employee,
                $monthStart,
                $monthEnd,
                $excludedDates,
                $monthGross > 0 || $monthExcludedPay > 0,
            );

            $months[] = [
                'year' => $year,
                'month' => $month,
                'label' => $cursor->format('Y-m'),
                'gross_raw' => round($monthGross, 2),
                'excluded_pay' => round($monthExcludedPay, 2),
                'includable_pay' => $monthIncludable,
                'worked_days' => round($monthWorked, 2),
                'excluded_days' => round($monthExcludedDays, 2),
            ];

            $grossRaw += $monthGross;
            $excludedPay += $monthExcludedPay;
            $workedDays += $monthWorked;
            $excludedDays += $monthExcludedDays;

            $cursor->addMonth();
        }

        return [
            'gross_raw' => round($grossRaw, 2),
            'excluded_pay' => round($excludedPay, 2),
            'includable_pay' => max(0.0, round($grossRaw - $excludedPay, 2)),
            'worked_days' => round($workedDays, 2),
            'excluded_days' => round($excludedDays, 2),
            'months' => $months,
            'exclusions' => $exclusions,
        ];
    }

    /**
     * @return Collection<int, LeaveRequest>
     */
    protected static function excludedLeavesOverlapping(Employee $employee, Carbon $periodStart, Carbon $periodEnd): Collection
    {
        return LeaveRequest::query()
            ->with('leaveRequestType')
            ->where('employee_id', $employee->getKey())
            ->where('status', LeaveRequestStatus::Confirmed)
            ->whereDate('date_from', '<=', $periodEnd->toDateString())
            ->whereDate('date_to', '>=', $periodStart->toDateString())
            ->get()
            ->filter(fn (LeaveRequest $leave): bool => self::isExcludedFromVdu($leave->leaveRequestType))
            ->values();
    }

    /**
     * @param  Collection<int, LeaveRequest>  $leaves
     * @return array<string, true>
     */
    protected static function excludedDateSet(Collection $leaves, Carbon $periodStart, Carbon $periodEnd): array
    {
        $dates = [];

        foreach ($leaves as $leave) {
            $from = Carbon::parse((string) $leave->date_from)->startOfDay()->max($periodStart);
            $to = Carbon::parse((string) $leave->date_to)->startOfDay()->min($periodEnd);

            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                if ($day->isWeekday()) {
                    $dates[$day->toDateString()] = true;
                }
            }
        }

        return $dates;
    }

    /**
     * @param  Collection<int, LeaveRequest>  $leaves
     * @return list<array{
     *     leave_request_id: int|null,
     *     type: string,
     *     date_from: string,
     *     date_to: string,
     *     days: float,
     *     amount: float,
     *     reason: string
     * }>
     */
    protected static function exclusionRows(Collection $leaves, Carbon $periodStart, Carbon $periodEnd): array
    {
        $rows = [];

        foreach ($leaves as $leave) {
            $overlapDays = self::overlapWeekdays($leave, $periodStart, $periodEnd);
            $amount = self::proratedLeaveAmount($leave, $periodStart, $periodEnd);
            $leaveType = $leave->leaveRequestType instanceof LeaveRequestType
                ? $leave->leaveRequestType
                : null;
            $typeName = $leaveType?->name ?: 'Leave';

            $rows[] = [
                'leave_request_id' => $leave->getKey() !== null ? (int) $leave->getKey() : null,
                'type' => $typeName,
                'date_from' => Carbon::parse((string) $leave->date_from)->toDateString(),
                'date_to' => Carbon::parse((string) $leave->date_to)->toDateString(),
                'days' => (float) $overlapDays,
                'amount' => round($amount, 2),
                'reason' => self::exclusionReason($typeName),
            ];
        }

        return $rows;
    }

    protected static function exclusionReason(string $typeName): string
    {
        $normalized = mb_strtolower($typeName);

        return match (true) {
            str_contains($normalized, 'mamadien'), str_contains($normalized, 'tėvadien') => 'Mamadienis / tėvadienis (excluded from VDU)',
            str_contains($normalized, 'nedarbing'), str_contains($normalized, 'liga') => 'Sick leave (excluded from VDU)',
            str_contains($normalized, 'neapmokam'), str_contains($normalized, 'nemokam') => 'Unpaid leave (excluded from VDU)',
            default => 'Leave pay / non-worked time (excluded from VDU)',
        };
    }

    /**
     * @param  Collection<int, LeaveRequest>  $leaves
     */
    protected static function monthExcludedPay(Collection $leaves, Carbon $monthStart, Carbon $monthEnd): float
    {
        $total = 0.0;

        foreach ($leaves as $leave) {
            $total += self::proratedLeaveAmount($leave, $monthStart, $monthEnd);
        }

        return $total;
    }

    protected static function proratedLeaveAmount(LeaveRequest $leave, Carbon $windowStart, Carbon $windowEnd): float
    {
        $gross = $leave->payment_gross !== null ? (float) $leave->payment_gross : 0.0;
        if ($gross <= 0) {
            return 0.0;
        }

        $leaveFrom = Carbon::parse((string) $leave->date_from)->startOfDay();
        $leaveTo = Carbon::parse((string) $leave->date_to)->startOfDay();
        $totalDays = self::countWeekdays($leaveFrom, $leaveTo);

        if ($totalDays <= 0) {
            return 0.0;
        }

        $overlap = self::overlapWeekdays($leave, $windowStart, $windowEnd);

        return $gross * ($overlap / $totalDays);
    }

    protected static function overlapWeekdays(LeaveRequest $leave, Carbon $windowStart, Carbon $windowEnd): int
    {
        $from = Carbon::parse((string) $leave->date_from)->startOfDay()->max($windowStart->copy()->startOfDay());
        $to = Carbon::parse((string) $leave->date_to)->startOfDay()->min($windowEnd->copy()->startOfDay());

        if ($to->lt($from)) {
            return 0;
        }

        return self::countWeekdays($from, $to);
    }

    protected static function monthGross(
        Employee $employee,
        int $year,
        int $month,
        Carbon $monthStart,
        Carbon $monthEnd,
    ): float {
        $payment = EmployeeMonthlyPayment::query()
            ->where('employee_id', $employee->getKey())
            ->whereDate('payment_date', '>=', $monthStart->copy()->startOfMonth()->toDateString())
            ->whereDate('payment_date', '<=', $monthStart->copy()->endOfMonth()->toDateString())
            ->orderByDesc('id')
            ->first();

        if ($payment instanceof EmployeeMonthlyPayment) {
            if ($payment->gross_amount !== null) {
                return (float) $payment->gross_amount;
            }

            return (float) ($payment->base_salary ?? 0) + (float) ($payment->bonus_payment ?? 0);
        }

        // No payroll row: still allow schedule-based worked days; earnings stay 0.
        unset($year, $month, $monthEnd);

        return 0.0;
    }

    /**
     * @param  array<string, true>  $excludedDates
     * @return array{0: float, 1: float} [workedDays, excludedDays]
     */
    protected static function monthWorkedDays(
        Employee $employee,
        Carbon $monthStart,
        Carbon $monthEnd,
        array $excludedDates,
        bool $hasPayrollSignal,
    ): array {
        $entries = WorkScheduleEntry::query()
            ->whereHas('workSchedule', fn ($query) => $query->where('employee_id', $employee->getKey()))
            ->whereDate('work_date', '>=', $monthStart->toDateString())
            ->whereDate('work_date', '<=', $monthEnd->toDateString())
            ->get(['work_date', 'hours', 'actual_hours', 'is_not_working_day']);

        $excludedInMonth = 0.0;
        foreach ($excludedDates as $date => $_) {
            $day = Carbon::parse($date);
            if ($day->betweenIncluded($monthStart, $monthEnd) && $day->isWeekday()) {
                $excludedInMonth++;
            }
        }

        if ($entries->isEmpty()) {
            if (! $hasPayrollSignal) {
                return [0.0, $excludedInMonth];
            }

            $weekdays = (float) self::countWeekdays($monthStart, $monthEnd);
            $worked = max(0.0, $weekdays - $excludedInMonth);

            return [$worked, $excludedInMonth];
        }

        $worked = 0.0;
        $excludedCounted = 0.0;

        foreach ($entries as $entry) {
            if ($entry->is_not_working_day) {
                continue;
            }

            $dateKey = $entry->work_date instanceof Carbon
                ? $entry->work_date->toDateString()
                : Carbon::parse((string) $entry->work_date)->toDateString();

            if (isset($excludedDates[$dateKey])) {
                $excludedCounted++;

                continue;
            }

            $hours = $entry->actual_hours !== null
                ? (float) $entry->actual_hours
                : (float) ($entry->hours ?? 0);

            if ($hours > 0) {
                $worked++;
            }
        }

        // Prefer the leave-calendar exclusion count when schedule rows missed some leave days.
        $excludedDays = max($excludedCounted, $excludedInMonth);

        return [$worked, $excludedDays];
    }

    protected static function contractDailyRate(Employee $employee, Carbon $asOf): ?float
    {
        $contract = EmployeeContract::query()
            ->where('employee_id', $employee->getKey())
            ->where('status', '!=', EmployeeContractStatus::Draft->value)
            ->whereDate('effective_date_from', '<=', $asOf->toDateString())
            ->where(function ($query) use ($asOf): void {
                $query->whereNull('valid_to')
                    ->orWhereDate('valid_to', '>=', $asOf->toDateString());
            })
            ->orderByDesc('effective_date_from')
            ->first();

        if ($contract === null) {
            $contract = EmployeeContract::query()
                ->where('employee_id', $employee->getKey())
                ->where('status', '!=', EmployeeContractStatus::Draft->value)
                ->orderByDesc('effective_date_from')
                ->first();
        }

        $base = (float) ($contract?->base_salary ?? 0);

        if ($base <= 0) {
            return null;
        }

        return $base / self::AVERAGE_MONTH_WORKING_DAYS;
    }

    protected static function applyMinimumDailyRate(float $daily, Carbon $leaveStart): float
    {
        $settings = PayrollTaxSetting::forYear((int) $leaveStart->year);
        $mma = (float) ($settings->mma ?? 0);

        if ($mma <= 0) {
            return $daily;
        }

        $monthStart = $leaveStart->copy()->startOfMonth();
        $monthEnd = $leaveStart->copy()->endOfMonth();
        $workingDaysInMonth = self::countWeekdays($monthStart, $monthEnd);

        if ($workingDaysInMonth <= 0) {
            return $daily;
        }

        $minimumDaily = $mma / $workingDaysInMonth;

        return max($daily, $minimumDaily);
    }

    /**
     * @param  list<array{
     *         year: int,
     *         month: int,
     *         label: string,
     *         gross_raw: float,
     *         excluded_pay: float,
     *         includable_pay: float,
     *         worked_days: float,
     *         excluded_days: float
     *     }>  $months
     * @param  list<array{
     *         leave_request_id: int|null,
     *         type: string,
     *         date_from: string,
     *         date_to: string,
     *         days: float,
     *         amount: float,
     *         reason: string
     *     }>  $exclusions
     * @return array{
     *     ok: bool,
     *     gross: float,
     *     message: string,
     *     daily_vdu: float,
     *     leave_working_days: int,
     *     period_from: ?string,
     *     period_to: ?string,
     *     period_earnings: float,
     *     period_earnings_raw: float,
     *     period_excluded_pay: float,
     *     period_worked_days: float,
     *     period_excluded_days: float,
     *     source: string,
     *     months: list<array{
     *         year: int,
     *         month: int,
     *         label: string,
     *         gross_raw: float,
     *         excluded_pay: float,
     *         includable_pay: float,
     *         worked_days: float,
     *         excluded_days: float
     *     }>,
     *     exclusions: list<array{
     *         leave_request_id: int|null,
     *         type: string,
     *         date_from: string,
     *         date_to: string,
     *         days: float,
     *         amount: float,
     *         reason: string
     *     }>
     * }
     */
    protected static function result(
        bool $ok,
        float $gross,
        string $message,
        float $dailyVdu = 0.0,
        int $leaveWorkingDays = 0,
        ?string $periodFrom = null,
        ?string $periodTo = null,
        float $periodEarnings = 0.0,
        float $periodEarningsRaw = 0.0,
        float $periodExcludedPay = 0.0,
        float $periodWorkedDays = 0.0,
        float $periodExcludedDays = 0.0,
        string $source = 'none',
        array $months = [],
        array $exclusions = [],
    ): array {
        return [
            'ok' => $ok,
            'gross' => round($gross, 2),
            'message' => $message,
            'daily_vdu' => $dailyVdu,
            'leave_working_days' => $leaveWorkingDays,
            'period_from' => $periodFrom,
            'period_to' => $periodTo,
            'period_earnings' => $periodEarnings,
            'period_earnings_raw' => $periodEarningsRaw,
            'period_excluded_pay' => $periodExcludedPay,
            'period_worked_days' => $periodWorkedDays,
            'period_excluded_days' => $periodExcludedDays,
            'source' => $source,
            'months' => $months,
            'exclusions' => $exclusions,
        ];
    }
}
