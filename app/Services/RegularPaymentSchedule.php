<?php

namespace App\Services;

use App\Enums\RegularPaymentPeriodicity;
use App\Models\RegularPayment;
use App\Models\RegularPaymentPeriod;
use Illuminate\Support\Carbon;

final class RegularPaymentSchedule
{
    public static function sync(RegularPayment $payment): void
    {
        $periodicity = $payment->periodicity;
        if (! $periodicity instanceof RegularPaymentPeriodicity || $payment->starts_on === null || $payment->ends_on === null) {
            return;
        }

        $cursor = Carbon::parse($payment->starts_on)->startOfDay();
        $end = Carbon::parse($payment->ends_on)->startOfDay();
        $keep = [];
        $guard = 0;

        while ($cursor->lte($end) && $guard < 600) {
            $key = $periodicity->periodKey($cursor);
            $keep[] = $key;

            $period = RegularPaymentPeriod::query()->firstOrNew([
                'regular_payment_id' => $payment->getKey(),
                'period_key' => $key,
            ]);
            $period->due_on = $cursor->toDateString();

            if ($payment->fixed_price && $period->recorded_at === null) {
                $period->amount = $payment->amount;
            }

            $period->save();

            $cursor = $periodicity->advance($cursor);
            $guard++;
        }

        RegularPaymentPeriod::query()
            ->where('regular_payment_id', $payment->getKey())
            ->whereNull('recorded_at')
            ->when($keep !== [], fn ($query) => $query->whereNotIn('period_key', $keep))
            ->delete();
    }
}
