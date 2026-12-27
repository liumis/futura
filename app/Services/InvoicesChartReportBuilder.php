<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Throwable;

final class InvoicesChartReportBuilder
{
    public const STATUS_ALL = 'all';

    public const STATUS_PAID = 'paid';

    public const STATUS_PARTLY_PAID = 'partly_paid';

    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_LATE = 'late';

    public const LATE_ANY = 'any';

    public const DATE_BASIS_INVOICE = 'invoice_date';

    public const DATE_BASIS_DUE = 'due_date';

    public const DIRECTION_ALL = 'all';

    public const DIRECTION_INCOME = 'income';

    public const DIRECTION_EXPENSE = 'expense';

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            self::STATUS_ALL => 'All',
            self::STATUS_PAID => 'Paid',
            self::STATUS_PARTLY_PAID => 'Partly paid',
            self::STATUS_UNPAID => 'Unpaid',
            self::STATUS_LATE => 'Late',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function tableStatusOptions(): array
    {
        return [
            self::STATUS_ALL => 'All',
            self::STATUS_PAID => 'Paid',
            self::STATUS_UNPAID => 'Unpaid',
            self::STATUS_LATE => 'Late',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function dateBasisOptions(): array
    {
        return [
            self::DATE_BASIS_INVOICE => 'Invoice date',
            self::DATE_BASIS_DUE => 'Payment due date',
        ];
    }

    public static function normalizeDateBasis(mixed $basis): string
    {
        return (string) $basis === self::DATE_BASIS_DUE
            ? self::DATE_BASIS_DUE
            : self::DATE_BASIS_INVOICE;
    }

    /**
     * @return array<string, string>
     */
    public static function lateDaysOptions(): array
    {
        return [
            self::LATE_ANY => 'Any',
            '1' => '1+ days late',
            '7' => '7+ days late',
            '15' => '15+ days late',
            '30' => '30+ days late',
            '60' => '60+ days late',
            '90' => '90+ days late',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function directionOptions(): array
    {
        return [
            self::DIRECTION_ALL => 'All',
            self::DIRECTION_INCOME => 'Income',
            self::DIRECTION_EXPENSE => 'Expense',
        ];
    }

    public static function normalizeDirection(mixed $direction): string
    {
        return match ((string) $direction) {
            self::DIRECTION_INCOME => self::DIRECTION_INCOME,
            self::DIRECTION_EXPENSE => self::DIRECTION_EXPENSE,
            default => self::DIRECTION_ALL,
        };
    }

    public static function normalizeStatus(mixed $status): string
    {
        return match ((string) $status) {
            self::STATUS_PAID => self::STATUS_PAID,
            self::STATUS_PARTLY_PAID => self::STATUS_PARTLY_PAID,
            self::STATUS_UNPAID => self::STATUS_UNPAID,
            self::STATUS_LATE => self::STATUS_LATE,
            default => self::STATUS_ALL,
        };
    }

    public static function normalizeLateDays(mixed $lateDays): ?int
    {
        if ($lateDays === null || $lateDays === '' || (string) $lateDays === self::LATE_ANY) {
            return null;
        }

        $days = (int) $lateDays;

        return $days > 0 ? $days : null;
    }

    /**
     * @return array{
     *     title: string,
     *     period_label: string,
     *     status: string,
     *     status_label: string,
     *     late_days: ?int,
     *     late_days_label: string,
     *     contact_id: ?int,
     *     contact_label: string,
     *     country: ?string,
     *     country_label: string,
     *     date_basis: string,
     *     date_basis_label: string,
     *     direction: string,
     *     direction_label: string,
     *     from: ?string,
     *     until: ?string,
     *     as_of: string,
     *     invoice_count: int,
     *     paid_count: int,
     *     partly_paid_count: int,
     *     unpaid_count: int,
     *     paid_total: float,
     *     partly_paid_total: float,
     *     unpaid_total: float,
     *     outstanding_total: float,
     *     due_to_pay_total: float,
     *     grand_total: float,
     *     days: list<array{
     *         day: string,
     *         label: string,
     *         paid: float,
     *         partly_paid: float,
     *         unpaid: float,
     *         due_to_pay: float
     *     }>,
     *     rows: list<array{
     *         id: int,
     *         number: string,
     *         invoice_date: ?string,
     *         due_date: ?string,
     *         company: string,
     *         status: string,
     *         status_label: string,
     *         amount: float,
     *         outstanding: float,
     *         days_late: int,
     *         days_until_due: ?int,
     *         due_label: string,
     *         due_tone: string,
     *         late: bool,
     *         sort_day: string
     *     }>
     * }
     */
    public static function build(
        mixed $from = null,
        mixed $until = null,
        mixed $status = self::STATUS_ALL,
        mixed $lateDays = self::LATE_ANY,
        mixed $contactId = null,
        mixed $country = null,
        mixed $asOf = null,
        mixed $dateBasis = self::DATE_BASIS_INVOICE,
        mixed $direction = self::DIRECTION_ALL,
    ): array {
        $status = self::normalizeStatus($status);
        $dateBasis = self::normalizeDateBasis($dateBasis);
        $direction = self::normalizeDirection($direction);
        $minLateDays = self::normalizeLateDays($lateDays);
        $fromDate = self::normalizeDate($from);
        $untilDate = self::normalizeDate($until);
        $asOfDate = self::asOf($asOf);
        $contactId = filled($contactId) ? (int) $contactId : null;
        $country = filled($country) ? trim((string) $country) : null;

        if ($fromDate !== null && $untilDate !== null && $fromDate > $untilDate) {
            [$fromDate, $untilDate] = [$untilDate, $fromDate];
        }

        $query = Invoice::query()
            ->with(['contact:id,company_name,company_country'])
            ->whereNotNull('invoice_date');

        if ($dateBasis === self::DATE_BASIS_INVOICE) {
            if ($fromDate !== null) {
                $query->whereDate('invoice_date', '>=', $fromDate);
            }

            if ($untilDate !== null) {
                $query->whereDate('invoice_date', '<=', $untilDate);
            }
        } else {
            // Due date = invoice_date + term; widen the SQL window, filter exact due in PHP.
            if ($untilDate !== null) {
                $query->whereDate('invoice_date', '<=', $untilDate);
            }

            if ($fromDate !== null) {
                $query->whereDate(
                    'invoice_date',
                    '>=',
                    Carbon::parse($fromDate)->subDays(400)->toDateString(),
                );
            }
        }

        if ($contactId !== null && $contactId > 0) {
            $query->where('contact_id', $contactId);
        }

        if ($country !== null) {
            $normalized = mb_strtolower($country);
            $query->whereHas('contact', function (Builder $contact) use ($normalized): void {
                $contact->whereRaw('LOWER(TRIM(company_country)) = ?', [$normalized]);
            });
        }

        $invoices = $query
            ->with(['expenseType:id,name'])
            ->orderBy('invoice_date')
            ->get([
                'id',
                'contact_id',
                'order_id',
                'invoice_number',
                'invoice_date',
                'payment_term',
                'sum_inc_vat',
                'sum_inc_vat_eur',
                'currency',
                'currency_rate',
                'paid',
                'paid_amount',
                'income_type_id',
                'expense_type_id',
                'is_own_account',
            ]);

        $paidTotal = 0.0;
        $partlyPaidTotal = 0.0;
        $unpaidTotal = 0.0;
        $outstandingTotal = 0.0;
        $dueToPayTotal = 0.0;
        $paidCount = 0;
        $partlyPaidCount = 0;
        $unpaidCount = 0;
        $byDay = [];
        $rows = [];

        foreach ($invoices as $invoice) {
            if ($direction === self::DIRECTION_INCOME && ! OpenInvoicesReportBuilder::isReceivableInvoice($invoice)) {
                continue;
            }

            if ($direction === self::DIRECTION_EXPENSE && ! OpenInvoicesReportBuilder::isPayableInvoice($invoice)) {
                continue;
            }

            $settlement = $invoice->paymentSettlementStatus();
            $daysLate = self::daysLate($invoice, $asOfDate);
            $daysUntilDue = self::daysUntilDue($invoice, $asOfDate);
            $paid = $settlement === self::STATUS_PAID;

            if ($status === self::STATUS_LATE) {
                if ($daysLate < 1) {
                    continue;
                }
            } elseif ($status !== self::STATUS_ALL && $settlement !== $status) {
                continue;
            }

            if ($minLateDays !== null && $daysLate < $minLateDays) {
                continue;
            }

            $dayKey = self::bucketDayKey($invoice, $dateBasis);
            if ($dayKey === null) {
                continue;
            }

            if ($fromDate !== null && $dayKey < $fromDate) {
                continue;
            }

            if ($untilDate !== null && $dayKey > $untilDate) {
                continue;
            }

            $amount = round(abs($invoice->amountInEur()), 2);
            $outstanding = round($invoice->outstandingAmountInEur(), 2);
            $dueDate = $invoice->dueDate()?->toDateString();
            $invoiceDate = $invoice->invoice_date instanceof Carbon
                ? $invoice->invoice_date->toDateString()
                : self::normalizeDate($invoice->invoice_date);

            // Cashflow on due date: still-to-pay amount; on invoice date: face total.
            $chartAmount = $dateBasis === self::DATE_BASIS_DUE
                ? ($settlement === self::STATUS_PAID ? $amount : $outstanding)
                : $amount;

            if (! isset($byDay[$dayKey])) {
                $byDay[$dayKey] = [
                    'paid' => 0.0,
                    'partly_paid' => 0.0,
                    'unpaid' => 0.0,
                    'due_to_pay' => 0.0,
                ];
            }

            if ($settlement === self::STATUS_PAID) {
                $paidTotal += $amount;
                $paidCount++;
                $byDay[$dayKey]['paid'] += $chartAmount;
            } elseif ($settlement === self::STATUS_PARTLY_PAID) {
                $partlyPaidTotal += $amount;
                $partlyPaidCount++;
                $outstandingTotal += $outstanding;
                $dueToPayTotal += $outstanding;
                $byDay[$dayKey]['partly_paid'] += $chartAmount;
                $byDay[$dayKey]['due_to_pay'] += $outstanding;
            } else {
                $unpaidTotal += $amount;
                $unpaidCount++;
                $outstandingTotal += $outstanding;
                $dueToPayTotal += $outstanding;
                $byDay[$dayKey]['unpaid'] += $chartAmount;
                $byDay[$dayKey]['due_to_pay'] += $outstanding;
            }

            $rows[] = [
                'id' => (int) $invoice->getKey(),
                'number' => filled($invoice->invoice_number)
                    ? (string) $invoice->invoice_number
                    : 'Invoice #'.$invoice->getKey(),
                'invoice_date' => $invoiceDate,
                'due_date' => $dueDate,
                'contact_id' => filled($invoice->contact_id) ? (int) $invoice->contact_id : null,
                'company' => (string) ($invoice->contact?->company_name ?: '—'),
                'status' => $settlement,
                'status_label' => self::statusOptions()[$settlement] ?? $settlement,
                'amount' => $amount,
                'outstanding' => $outstanding,
                'days_late' => $daysLate,
                'days_until_due' => $daysUntilDue,
                'due_label' => self::dueLabel($paid, $daysUntilDue),
                'due_tone' => self::dueTone($paid, $daysUntilDue),
                'late' => $daysLate > 0,
                'sort_day' => $dayKey,
            ];
        }

        ksort($byDay);

        $days = [];
        foreach ($byDay as $day => $bucket) {
            $days[] = [
                'day' => $day,
                'label' => Carbon::parse($day)->format('Y-m-d'),
                'paid' => round($bucket['paid'], 2),
                'partly_paid' => round($bucket['partly_paid'], 2),
                'unpaid' => round($bucket['unpaid'], 2),
                'due_to_pay' => round($bucket['due_to_pay'], 2),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            return [$a['sort_day'], $a['company'], $a['number']]
                <=> [$b['sort_day'], $b['company'], $b['number']];
        });

        $invoiceCount = $paidCount + $partlyPaidCount + $unpaidCount;
        $grandTotal = round($paidTotal + $partlyPaidTotal + $unpaidTotal, 2);

        return [
            'title' => $dateBasis === self::DATE_BASIS_DUE
                ? 'Invoices by payment due date'
                : 'Invoices by payment status',
            'period_label' => self::periodLabel($fromDate, $untilDate),
            'date_basis' => $dateBasis,
            'date_basis_label' => self::dateBasisOptions()[$dateBasis] ?? 'Invoice date',
            'direction' => $direction,
            'direction_label' => self::directionOptions()[$direction] ?? 'All',
            'status' => $status,
            'status_label' => self::statusOptions()[$status] ?? 'All',
            'late_days' => $minLateDays,
            'late_days_label' => $minLateDays === null
                ? 'Any late days'
                : $minLateDays.'+ days late',
            'contact_id' => $contactId,
            'contact_label' => self::contactLabel($contactId),
            'country' => $country,
            'country_label' => $country !== null && $country !== '' ? $country : 'All countries',
            'from' => $fromDate,
            'until' => $untilDate,
            'as_of' => $asOfDate->toDateString(),
            'invoice_count' => $invoiceCount,
            'paid_count' => $paidCount,
            'partly_paid_count' => $partlyPaidCount,
            'unpaid_count' => $unpaidCount,
            'paid_total' => round($paidTotal, 2),
            'partly_paid_total' => round($partlyPaidTotal, 2),
            'unpaid_total' => round($unpaidTotal, 2),
            'outstanding_total' => round($outstandingTotal, 2),
            'due_to_pay_total' => round($dueToPayTotal, 2),
            'grand_total' => $grandTotal,
            'days' => $days,
            'rows' => $rows,
        ];
    }

    public static function formatDate(?string $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (Throwable) {
            return $value;
        }
    }

    private static function bucketDayKey(Invoice $invoice, string $dateBasis): ?string
    {
        if ($dateBasis === self::DATE_BASIS_DUE) {
            $due = $invoice->dueDate();

            return $due?->toDateString();
        }

        if ($invoice->invoice_date instanceof Carbon) {
            return $invoice->invoice_date->toDateString();
        }

        try {
            return Carbon::parse((string) $invoice->invoice_date)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    public static function formatEuro(float $value): string
    {
        return number_format($value, 2, '.', '').' €';
    }

    public static function daysLate(Invoice $invoice, ?Carbon $asOf = null): int
    {
        if ($invoice->isFullyPaid()) {
            return 0;
        }

        $daysUntilDue = self::daysUntilDue($invoice, $asOf);
        if ($daysUntilDue === null || $daysUntilDue >= 0) {
            return 0;
        }

        return abs($daysUntilDue);
    }

    public static function daysUntilDue(Invoice $invoice, ?Carbon $asOf = null): ?int
    {
        $due = $invoice->dueDate();
        if ($due === null) {
            return null;
        }

        $asOfDate = ($asOf ?? now())->copy()->startOfDay();

        return (int) $asOfDate->diffInDays($due->copy()->startOfDay(), false);
    }

    public static function dueLabel(bool $paid, ?int $daysUntilDue): string
    {
        if ($paid || $daysUntilDue === null) {
            return '';
        }

        if ($daysUntilDue < 0) {
            return 'Late '.abs($daysUntilDue).'d';
        }

        if ($daysUntilDue === 0) {
            return 'Due today';
        }

        return 'Left '.$daysUntilDue.'d';
    }

    public static function dueTone(bool $paid, ?int $daysUntilDue): string
    {
        if ($paid || $daysUntilDue === null) {
            return 'muted';
        }

        if ($daysUntilDue < 0) {
            return 'late';
        }

        return 'soon';
    }

    private static function contactLabel(?int $contactId): string
    {
        if ($contactId === null || $contactId < 1) {
            return 'All counterparts';
        }

        $name = Contact::query()->whereKey($contactId)->value('company_name');

        return filled($name) ? (string) $name : 'Counterpart #'.$contactId;
    }

    private static function asOf(mixed $value): Carbon
    {
        try {
            if ($value !== null && $value !== '') {
                return Carbon::parse((string) $value)->startOfDay();
            }
        } catch (Throwable) {
            // fall through
        }

        return now()->copy()->startOfDay();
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
