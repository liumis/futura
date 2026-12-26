<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Payment;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Throwable;

final class OpenInvoicesReportBuilder
{
    public const SIDE_RECEIVABLE = 'receivable';

    public const SIDE_PAYABLE = 'payable';

    public const SIDE_CONTRACT = 'contract';

    public const SIDE_CHART = 'chart';

    public const BUCKET_ALL = 'all';

    public const BUCKET_DUE_SOON = 'due_soon';

    public const BUCKET_LATE = 'late';

    public const BUCKET_CURRENT = 'current';

    public const BUCKET_1_30 = '1-30';

    public const BUCKET_31_60 = '31-60';

    public const BUCKET_61 = '61+';

    public const DUE_SOON_DAYS = 10;

    /**
     * @return array<string, string>
     */
    public static function sideOptions(): array
    {
        return [
            self::SIDE_RECEIVABLE => 'Customers owe us',
            self::SIDE_PAYABLE => 'We owe suppliers',
            self::SIDE_CONTRACT => 'Contracts',
            self::SIDE_CHART => 'Chart',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function bucketOptions(): array
    {
        return [
            self::BUCKET_ALL => 'All open',
            self::BUCKET_DUE_SOON => 'Due in 10 days',
            self::BUCKET_LATE => 'Late',
            self::BUCKET_CURRENT => 'Not yet due',
            self::BUCKET_1_30 => '1–30 overdue',
            self::BUCKET_31_60 => '31–60 overdue',
            self::BUCKET_61 => '61+ overdue',
        ];
    }

    public static function normalizeSide(mixed $side): string
    {
        $side = (string) $side;

        return array_key_exists($side, self::sideOptions())
            ? $side
            : self::SIDE_RECEIVABLE;
    }

    public static function normalizeBucket(mixed $bucket): string
    {
        $bucket = (string) $bucket;

        return array_key_exists($bucket, self::bucketOptions())
            ? $bucket
            : self::BUCKET_ALL;
    }

    public static function isChartSide(mixed $side): bool
    {
        return self::normalizeSide($side) === self::SIDE_CHART;
    }

    public static function isPayableSide(mixed $side): bool
    {
        $side = self::normalizeSide($side);

        return $side === self::SIDE_PAYABLE || $side === self::SIDE_CONTRACT;
    }

    public static function isPayableInvoice(Invoice $invoice): bool
    {
        return self::sideFor($invoice) === self::SIDE_PAYABLE;
    }

    public static function isReceivableInvoice(Invoice $invoice): bool
    {
        return self::sideFor($invoice) === self::SIDE_RECEIVABLE;
    }

    /**
     * @return array{
     *     side: string,
     *     side_label: string,
     *     bucket: string,
     *     bucket_label: string,
     *     as_of: string,
     *     still_label: string,
     *     open_count: int,
     *     open_total: float,
     *     overdue_count: int,
     *     overdue_total: float,
     *     due_soon_count: int,
     *     due_soon_total: float,
     *     buckets: array<string, int>,
     *     rows: list<array{
     *         id: int,
     *         contact_id: int|null,
     *         company: string,
     *         number: string,
     *         due_date: string|null,
     *         term_days: int,
     *         days: int|null,
     *         days_label: string,
     *         days_tone: string,
     *         bucket: string,
     *         total: float,
     *         paid: float,
     *         outstanding: float,
     *         pay_amount: float,
     *         payable: bool,
     *         selection_key: string,
     *         source: string
     *     }>
     * }
     */
    public static function build(mixed $side = self::SIDE_RECEIVABLE, mixed $bucket = self::BUCKET_ALL, mixed $asOf = null): array
    {
        $side = self::normalizeSide($side);
        $bucket = self::normalizeBucket($bucket);
        $asOfDate = self::asOf($asOf);

        $sideRows = $side === self::SIDE_CONTRACT
            ? self::contractRows($asOfDate)
            : self::invoiceRows($side === self::SIDE_CHART ? self::SIDE_RECEIVABLE : $side, $asOfDate);

        usort($sideRows, function (array $left, array $right): int {
            $leftDays = $left['days'];
            $rightDays = $right['days'];

            if ($leftDays === null && $rightDays === null) {
                return [$left['company'], $left['number']] <=> [$right['company'], $right['number']];
            }

            if ($leftDays === null) {
                return 1;
            }

            if ($rightDays === null) {
                return -1;
            }

            if ($leftDays !== $rightDays) {
                return $leftDays <=> $rightDays;
            }

            return [$left['company'], $left['number']] <=> [$right['company'], $right['number']];
        });

        $openTotal = 0.0;
        $overdueTotal = 0.0;
        $dueSoonTotal = 0.0;
        $overdueCount = 0;
        $dueSoonCount = 0;
        $buckets = [
            self::BUCKET_ALL => count($sideRows),
            self::BUCKET_DUE_SOON => 0,
            self::BUCKET_LATE => 0,
            self::BUCKET_CURRENT => 0,
            self::BUCKET_1_30 => 0,
            self::BUCKET_31_60 => 0,
            self::BUCKET_61 => 0,
        ];

        foreach ($sideRows as $row) {
            $openTotal += $row['outstanding'];
            $buckets[$row['bucket']]++;

            if ($row['days'] !== null && $row['days'] < 0) {
                $overdueCount++;
                $overdueTotal += $row['outstanding'];
                $buckets[self::BUCKET_LATE]++;
            } elseif (self::isDueSoon($row['days'])) {
                $dueSoonCount++;
                $dueSoonTotal += $row['outstanding'];
                $buckets[self::BUCKET_DUE_SOON]++;
            }
        }

        $rows = array_values(array_filter(
            $sideRows,
            fn (array $row): bool => self::rowMatchesBucket($row, $bucket),
        ));

        return [
            'side' => $side,
            'side_label' => self::sideOptions()[$side],
            'bucket' => $bucket,
            'bucket_label' => self::bucketOptions()[$bucket],
            'as_of' => $asOfDate->toDateString(),
            'still_label' => match ($side) {
                self::SIDE_RECEIVABLE => 'Still to collect',
                self::SIDE_CONTRACT => 'Still to pay',
                default => 'Still to pay',
            },
            'open_count' => count($sideRows),
            'open_total' => round($openTotal, 2),
            'overdue_count' => $overdueCount,
            'overdue_total' => round($overdueTotal, 2),
            'due_soon_count' => $dueSoonCount,
            'due_soon_total' => round($dueSoonTotal, 2),
            'buckets' => $buckets,
            'rows' => $rows,
        ];
    }

    public static function money(float $amount): string
    {
        return Money::format($amount);
    }

    public static function formatDate(?string $date): string
    {
        if (! filled($date)) {
            return '—';
        }

        try {
            return Carbon::parse($date)->format('Y-m-d');
        } catch (Throwable) {
            return '—';
        }
    }

    /**
     * @return list<array{
     *     id: int,
     *     contact_id: int|null,
     *     company: string,
     *     number: string,
     *     due_date: string|null,
     *     term_days: int,
     *     days: int|null,
     *     days_label: string,
     *     days_tone: string,
     *     bucket: string,
     *     total: float,
     *     paid: float,
     *     outstanding: float,
     *     pay_amount: float,
     *     payable: bool,
     *     selection_key: string,
     *     source: string
     * }>
     */
    private static function invoiceRows(string $side, Carbon $asOfDate): array
    {
        $sideRows = [];

        $invoices = Invoice::query()
            ->with(['contact', 'order.user'])
            ->where('paid', false)
            ->where(function (Builder $query): void {
                $query->where('is_draft', false)->orWhereNull('is_draft');
            })
            ->get();

        foreach ($invoices as $invoice) {
            if ($invoice->isDraft() || self::sideFor($invoice) !== $side) {
                continue;
            }

            $outstanding = round($invoice->outstandingAmountInEur(), 2);
            if ($outstanding <= 0.005) {
                continue;
            }

            $total = round(abs($invoice->amountInEur()), 2);
            $paid = max(0, round($total - $outstanding, 2));
            $days = self::daysUntilDue($invoice, $asOfDate);
            $recordId = (int) $invoice->getKey();
            $payAmount = round($invoice->outstandingAmount(), 2);

            $sideRows[] = [
                'id' => $recordId,
                'contact_id' => filled($invoice->contact_id) ? (int) $invoice->contact_id : null,
                'company' => $invoice->counterpartLabel(),
                'number' => $invoice->displayNumber(),
                'due_date' => optional($invoice->dueDate())?->toDateString(),
                'term_days' => $invoice->effectivePaymentTermDays(),
                'days' => $days,
                'days_label' => self::daysLabel($days),
                'days_tone' => self::daysTone($days),
                'bucket' => self::bucketForDays($days),
                'total' => $total,
                'paid' => $paid,
                'outstanding' => $outstanding,
                'pay_amount' => $payAmount,
                'payable' => $side === self::SIDE_PAYABLE && $payAmount > 0.004,
                'selection_key' => 'invoice_'.$recordId,
                'source' => 'invoice',
            ];
        }

        return $sideRows;
    }

    /**
     * @return list<array{
     *     id: int,
     *     contact_id: int|null,
     *     company: string,
     *     number: string,
     *     due_date: string|null,
     *     term_days: int,
     *     days: int|null,
     *     days_label: string,
     *     days_tone: string,
     *     bucket: string,
     *     total: float,
     *     paid: float,
     *     outstanding: float,
     *     pay_amount: float,
     *     payable: bool,
     *     selection_key: string,
     *     source: string
     * }>
     */
    private static function contractRows(Carbon $asOfDate): array
    {
        $rows = [];
        $horizon = $asOfDate->copy()->addDays(60)->startOfDay();

        foreach (Payment::query()->with('contact')->get() as $payment) {
            if ($payment->isOneTime() && (bool) $payment->paid) {
                continue;
            }

            $amount = round((float) $payment->amount, 2);
            if ($amount <= 0.005) {
                continue;
            }

            foreach (self::contractOccurrenceDates($payment, $asOfDate, $horizon) as $due) {
                $recordId = (int) $payment->getKey();
                $dueDate = $due->toDateString();
                $days = (int) $asOfDate->copy()->startOfDay()->diffInDays($due->copy()->startOfDay(), false);
                $contact = $payment->contact;
                $company = $contact instanceof Contact && filled($contact->company_name)
                    ? (string) $contact->company_name
                    : '—';

                $rows[] = [
                    'id' => $recordId,
                    'contact_id' => filled($payment->contact_id) ? (int) $payment->contact_id : null,
                    'company' => $company,
                    'number' => (string) $payment->name,
                    'due_date' => $dueDate,
                    'term_days' => 0,
                    'days' => $days,
                    'days_label' => self::daysLabel($days),
                    'days_tone' => self::daysTone($days),
                    'bucket' => self::bucketForDays($days),
                    'total' => $amount,
                    'paid' => 0.0,
                    'outstanding' => $amount,
                    'pay_amount' => $amount,
                    'payable' => true,
                    'selection_key' => 'contract_'.$recordId.'_'.str_replace('-', '', $dueDate),
                    'source' => 'contract',
                ];
            }
        }

        return $rows;
    }

    /**
     * @return list<Carbon>
     */
    private static function contractOccurrenceDates(Payment $payment, Carbon $asOf, Carbon $horizon): array
    {
        if ($payment->isOneTime()) {
            return $payment->occurrences(null, null);
        }

        $all = $payment->occurrences(null, $horizon);
        $dates = [];

        $dueOrPast = array_values(array_filter(
            $all,
            fn (Carbon $date): bool => ! $date->gt($asOf),
        ));

        if ($dueOrPast !== []) {
            $dates[] = $dueOrPast[array_key_last($dueOrPast)];
        }

        foreach ($all as $date) {
            if ($date->gt($asOf) && ! $date->gt($horizon)) {
                $dates[] = $date;
            }
        }

        return $dates;
    }

    /**
     * @param  array{days: int|null, bucket: string}  $row
     */
    private static function rowMatchesBucket(array $row, string $bucket): bool
    {
        return match ($bucket) {
            self::BUCKET_ALL => true,
            self::BUCKET_DUE_SOON => self::isDueSoon($row['days']),
            self::BUCKET_LATE => $row['days'] !== null && $row['days'] < 0,
            default => $row['bucket'] === $bucket,
        };
    }

    private static function sideFor(Invoice $invoice): ?string
    {
        if ($invoice->is_own_account || $invoice->looksLikeOwnAccountTransfer()) {
            return null;
        }

        if ($invoice->looksLikeSalesInvoice() || $invoice->displayAmountKind() === 'income') {
            return self::SIDE_RECEIVABLE;
        }

        return self::SIDE_PAYABLE;
    }

    private static function daysUntilDue(Invoice $invoice, Carbon $asOf): ?int
    {
        $due = $invoice->dueDate();
        if ($due === null) {
            return null;
        }

        return (int) $asOf->copy()->startOfDay()->diffInDays($due->copy()->startOfDay(), false);
    }

    private static function bucketForDays(?int $days): string
    {
        if ($days === null || $days >= 0) {
            return self::BUCKET_CURRENT;
        }

        $late = abs($days);
        if ($late <= 30) {
            return self::BUCKET_1_30;
        }

        if ($late <= 60) {
            return self::BUCKET_31_60;
        }

        return self::BUCKET_61;
    }

    private static function isDueSoon(?int $days): bool
    {
        return $days !== null && $days >= 0 && $days < self::DUE_SOON_DAYS;
    }

    private static function daysLabel(?int $days): string
    {
        if ($days === null) {
            return '—';
        }

        if ($days < 0) {
            return abs($days).' overdue';
        }

        if ($days === 0) {
            return 'due today';
        }

        return $days.' left';
    }

    private static function daysTone(?int $days): string
    {
        if ($days === null) {
            return 'muted';
        }

        if ($days < 0) {
            return 'late';
        }

        if (self::isDueSoon($days)) {
            return 'soon';
        }

        return 'ok';
    }

    private static function asOf(mixed $asOf): Carbon
    {
        if ($asOf instanceof Carbon) {
            return $asOf->copy()->startOfDay();
        }

        if (filled($asOf)) {
            try {
                return Carbon::parse((string) $asOf)->startOfDay();
            } catch (Throwable) {
            }
        }

        return now()->copy()->startOfDay();
    }
}
