<?php

namespace App\Services;

use App\Enums\BankStatementDirection;
use App\Models\BankStatementTransaction;
use Illuminate\Support\Carbon;
use Throwable;

final class BankPaymentsChartReportBuilder
{
    public const METRIC_SUM = 'sum';

    public const METRIC_COUNT = 'count';

    public static function normalizeMetric(mixed $metric): string
    {
        return (string) $metric === self::METRIC_COUNT
            ? self::METRIC_COUNT
            : self::METRIC_SUM;
    }

    /**
     * @return array{
     *     metric: string,
     *     metric_label: string,
     *     title: string,
     *     unit_label: string,
     *     period_label: string,
     *     from: ?string,
     *     until: ?string,
     *     days: list<array{
     *         day: string,
     *         label: string,
     *         income: float,
     *         outcome: float,
     *         value: float
     *     }>,
     *     transactions: int,
     *     income_total: float,
     *     outcome_total: float,
     *     net_total: float,
     *     grand_total: float
     * }
     */
    public static function build(
        mixed $from = null,
        mixed $until = null,
        mixed $metric = self::METRIC_SUM,
    ): array {
        $metric = self::normalizeMetric($metric);
        $fromDate = self::normalizeDate($from);
        $untilDate = self::normalizeDate($until);

        if ($fromDate !== null && $untilDate !== null && $fromDate > $untilDate) {
            [$fromDate, $untilDate] = [$untilDate, $fromDate];
        }

        $query = BankStatementTransaction::query()
            ->whereNotNull('booking_date');

        if ($fromDate !== null) {
            $query->whereDate('booking_date', '>=', $fromDate);
        }

        if ($untilDate !== null) {
            $query->whereDate('booking_date', '<=', $untilDate);
        }

        $transactions = $query
            ->orderBy('booking_date')
            ->get(['booking_date', 'direction', 'amount']);

        $byDay = [];
        $incomeTotal = 0.0;
        $outcomeTotal = 0.0;

        foreach ($transactions as $transaction) {
            $day = $transaction->booking_date instanceof Carbon
                ? $transaction->booking_date->toDateString()
                : Carbon::parse((string) $transaction->booking_date)->toDateString();

            if (! isset($byDay[$day])) {
                $byDay[$day] = [
                    'income_sum' => 0.0,
                    'outcome_sum' => 0.0,
                    'income_count' => 0,
                    'outcome_count' => 0,
                ];
            }

            $amount = (float) $transaction->amount;
            $isIncome = $transaction->direction === BankStatementDirection::Credit;

            if ($isIncome) {
                $incomeTotal += $amount;
                $byDay[$day]['income_sum'] += $amount;
                $byDay[$day]['income_count']++;
            } else {
                $outcomeTotal += $amount;
                $byDay[$day]['outcome_sum'] += $amount;
                $byDay[$day]['outcome_count']++;
            }
        }

        ksort($byDay);

        $days = [];

        foreach ($byDay as $day => $bucket) {
            $income = $metric === self::METRIC_COUNT
                ? (float) $bucket['income_count']
                : round($bucket['income_sum'], 2);
            $outcome = $metric === self::METRIC_COUNT
                ? (float) $bucket['outcome_count']
                : round($bucket['outcome_sum'], 2);

            $days[] = [
                'day' => $day,
                'label' => Carbon::parse($day)->format('Y-m-d'),
                'income' => $income,
                'outcome' => $outcome,
                // Combined absolute flow (kept for tests / summary).
                'value' => round($income + $outcome, 2),
            ];
        }

        return [
            'metric' => $metric,
            'metric_label' => $metric === self::METRIC_COUNT ? 'Count' : 'Sum',
            'title' => $metric === self::METRIC_COUNT
                ? 'Bank payments by day (count)'
                : 'Bank payments by day (sum)',
            'unit_label' => $metric === self::METRIC_COUNT ? 'txns' : '€',
            'period_label' => self::periodLabel($fromDate, $untilDate),
            'from' => $fromDate,
            'until' => $untilDate,
            'days' => $days,
            'transactions' => $transactions->count(),
            'income_total' => round($incomeTotal, 2),
            'outcome_total' => round($outcomeTotal, 2),
            'net_total' => round($incomeTotal - $outcomeTotal, 2),
            'grand_total' => $metric === self::METRIC_COUNT
                ? (float) $transactions->count()
                : round($incomeTotal + $outcomeTotal, 2),
        ];
    }

    public static function formatValue(float $value, string $metric = self::METRIC_SUM): string
    {
        $metric = self::normalizeMetric($metric);

        if ($metric === self::METRIC_COUNT) {
            return number_format((int) round($value));
        }

        return number_format($value, 2, '.', '').' €';
    }

    private static function normalizeDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    private static function periodLabel(?string $from, ?string $until): string
    {
        if ($from !== null && $until !== null) {
            return $from.' → '.$until;
        }

        if ($from !== null) {
            return 'From '.$from;
        }

        if ($until !== null) {
            return 'Until '.$until;
        }

        return 'All dates';
    }
}
