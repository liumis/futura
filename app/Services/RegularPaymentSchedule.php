<?php

namespace App\Services;

use App\Models\RegularPayment;
use App\Models\RegularPaymentPeriod;
use Illuminate\Support\Carbon;

final class RegularPaymentSchedule
{
    public static function sync(RegularPayment $payment): void
    {
        if ($payment->starts_on === null || $payment->ends_on === null) {
            return;
        }

        $interval = max(1, (int) $payment->interval_months);
        $dueDay = $payment->resolvedDueDay();
        $start = Carbon::parse($payment->starts_on)->startOfDay();
        $end = Carbon::parse($payment->ends_on)->startOfDay();
        $month = $start->copy()->startOfMonth();
        $keep = [];
        $guard = 0;

        while ($month->lte($end) && $guard < 600) {
            $due = self::dueDateInMonth($month, $dueDay);

            if ($due->gte($start) && $due->lte($end)) {
                $key = $due->format('Y-m');
                $keep[] = $key;

                $period = RegularPaymentPeriod::query()->firstOrNew([
                    'regular_payment_id' => $payment->getKey(),
                    'period_key' => $key,
                ]);
                $period->due_on = $due->toDateString();

                if ($payment->fixed_price && $period->recorded_at === null) {
                    $period->amount = $payment->amount;
                }

                $period->save();
            }

            $month = $month->copy()->addMonthsNoOverflow($interval)->startOfMonth();
            $guard++;
        }

        RegularPaymentPeriod::query()
            ->where('regular_payment_id', $payment->getKey())
            ->whereNull('recorded_at')
            ->when($keep !== [], fn ($query) => $query->whereNotIn('period_key', $keep))
            ->delete();
    }

    public static function dueDateInMonth(Carbon $month, int $dueDay): Carbon
    {
        $day = max(1, min(31, $dueDay));
        $lastDay = $month->copy()->endOfMonth()->day;

        return $month->copy()->startOfMonth()->day(min($day, $lastDay))->startOfDay();
    }
}
