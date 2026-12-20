<?php

namespace App\Services;

use App\Enums\AdminModule;
use App\Enums\NotificationType;
use App\Filament\Admin\Resources\RegularPayments\RegularPaymentResource;
use App\Models\RegularPayment;
use App\Models\RegularPaymentPeriod;
use App\Models\User;
use App\Notifications\RegularPaymentNotification;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class RegularPaymentNotifier
{
    public static function run(?Carbon $baseDate = null): int
    {
        $today = ($baseDate ?? now())->copy()->startOfDay();
        $sent = 0;

        RegularPayment::query()
            ->with('contact')
            ->where('is_active', true)
            ->orderBy('id')
            ->each(function (RegularPayment $payment) use ($today, &$sent): void {
                RegularPaymentSchedule::sync($payment);

                $windowEnd = $today->copy()->addDays(max(0, (int) $payment->notify_days_before));

                $periods = $payment->periods()
                    ->whereNull('notified_at')
                    ->whereNull('paid_at')
                    ->whereDate('due_on', '<=', $windowEnd->toDateString())
                    ->get();

                foreach ($periods as $period) {
                    if ($period instanceof RegularPaymentPeriod) {
                        $sent += self::notifyPeriod($payment, $period);
                    }
                }
            });

        return $sent;
    }

    private static function notifyPeriod(RegularPayment $payment, RegularPaymentPeriod $period): int
    {
        $url = RegularPaymentResource::getUrl('edit', ['record' => $payment]);
        $due = $period->dueDateString() ?? '';
        $needsAmount = ! $payment->fixed_price && $period->amount === null;

        $title = $needsAmount
            ? 'Enter amount for regular payment'
            : 'Upcoming regular payment';
        $payee = $payment->payeeName();
        $label = $payment->name.($payee !== null ? ' · '.$payee : '');
        $body = $needsAmount
            ? $label.' — '.$period->period_key.' is due '.$due.'. Enter this period’s amount.'
            : $label.' — '.$due.($period->amount !== null ? ' · '.Money::format($period->amount) : '');

        $delivered = 0;

        foreach (self::recipients() as $user) {
            $user->notify(new RegularPaymentNotification(
                regularPaymentId: (int) $payment->getKey(),
                periodId: (int) $period->getKey(),
                title: $title,
                body: $body,
                url: $url,
            ));

            NotificationLogWriter::log(
                recipient: $user,
                channel: 'database',
                notificationType: NotificationType::RegularPayment->value,
                title: $title,
                body: $body,
                url: $url,
                metadata: [
                    'regular_payment_id' => (int) $payment->getKey(),
                    'regular_payment_period_id' => (int) $period->getKey(),
                    'period_key' => $period->period_key,
                ],
            );

            $delivered++;
        }

        $period->forceFill(['notified_at' => now()])->save();

        return $delivered;
    }

    /**
     * @return Collection<int, User>
     */
    public static function recipients(): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', User::ROLE_CUSTOMER))
            ->with('roles')
            ->get()
            ->filter(fn (User $user): bool => $user->canAccessModule(AdminModule::Finances)
                && $user->wantsNotification(NotificationType::RegularPayment))
            ->values();
    }
}
