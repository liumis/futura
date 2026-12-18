<?php

namespace App\Models;

use App\Enums\EmployeeMonthlyPaymentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class EmployeeMonthlyPayment extends Model
{
    protected $fillable = [
        'employee_id',
        'payment_date',
        'base_salary',
        'bonus_payment',
        'income_in_kind_monthly',
        'income_in_kind_one_time',
        'gross_amount',
        'npd_amount',
        'sodra_employee_amount',
        'sodra_employer_amount',
        'gpm_amount',
        'net_amount',
        'comment',
        'status',
        'employee_payment_report_id',
        'payslip_document_id',
        'payslip_en_document_id',
        'payslip_generated_at',
        'payslip_sent_at',
        'payslip_sent_to',
        'payslip_send_status',
        'payslip_send_error',
        'payslip_sent_by',
        'bonus_order_document_id',
        'shareholder_decision_document_id',
        'is_paid',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'base_salary' => 'decimal:2',
            'bonus_payment' => 'decimal:2',
            'income_in_kind_monthly' => 'decimal:2',
            'income_in_kind_one_time' => 'decimal:2',
            'gross_amount' => 'decimal:2',
            'npd_amount' => 'decimal:2',
            'sodra_employee_amount' => 'decimal:2',
            'sodra_employer_amount' => 'decimal:2',
            'gpm_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'status' => EmployeeMonthlyPaymentStatus::class,
            'is_paid' => 'boolean',
            'paid_at' => 'datetime',
            'payslip_generated_at' => 'datetime',
            'payslip_sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function paymentReport(): BelongsTo
    {
        return $this->belongsTo(EmployeePaymentReport::class, 'employee_payment_report_id');
    }

    /**
     * Lithuanian payslip (older rows may still hold the former bilingual PDF).
     *
     * @return BelongsTo<Document, $this>
     */
    public function payslipDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'payslip_document_id');
    }

    /**
     * @return BelongsTo<Document, $this>
     */
    public function payslipEnDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'payslip_en_document_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function payslipSentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payslip_sent_by');
    }

    public function payslipStatusLabel(): string
    {
        return match ($this->payslip_send_status) {
            'sent' => 'Sent',
            'failed' => 'Not sent',
            'blocked' => 'Not sent',
            default => filled($this->payslip_document_id) ? 'Not sent' : 'Not generated',
        };
    }

    public function payslipStatusColor(): string
    {
        return match ($this->payslip_send_status) {
            'sent' => 'success',
            'failed' => 'danger',
            'blocked' => 'warning',
            default => filled($this->payslip_document_id) ? 'danger' : 'gray',
        };
    }

    public function bankStatementTransactions(): HasMany
    {
        return $this->hasMany(BankStatementTransaction::class);
    }

    public function bonusOrderDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'bonus_order_document_id');
    }

    public function shareholderDecisionDocument(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'shareholder_decision_document_id');
    }

    public function hasBonus(): bool
    {
        return round((float) ($this->bonus_payment ?? 0), 2) > 0;
    }

    /**
     * Non-cash benefits taxed in gross (car, gifts, etc.).
     */
    public function incomeInKindTotal(): float
    {
        return round(
            (float) ($this->income_in_kind_monthly ?? 0) + (float) ($this->income_in_kind_one_time ?? 0),
            2,
        );
    }

    /**
     * Cash wage components only — used for VDU base (excludes income in kind).
     */
    public function cashGrossForVdu(): float
    {
        if ($this->gross_amount !== null) {
            return max(0.0, round((float) $this->gross_amount - $this->incomeInKindTotal(), 2));
        }

        return round(
            (float) ($this->base_salary ?? 0) + (float) ($this->bonus_payment ?? 0),
            2,
        );
    }

    public function scopeForDate(Builder $query, Carbon|string $date): Builder
    {
        $day = $date instanceof Carbon ? $date->toDateString() : Carbon::parse($date)->toDateString();

        return $query->whereDate('payment_date', $day);
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->where('status', EmployeeMonthlyPaymentStatus::Open->value);
    }

    public function isLocked(): bool
    {
        return ($this->status ?? EmployeeMonthlyPaymentStatus::Open)->isLocked();
    }

    public function markPayed(): void
    {
        if ($this->status === EmployeeMonthlyPaymentStatus::Payed) {
            return;
        }

        $this->forceFill([
            'status' => EmployeeMonthlyPaymentStatus::Payed,
            'is_paid' => true,
            'paid_at' => now(),
        ])->save();
    }

    public function markWrong(): void
    {
        if ($this->status !== EmployeeMonthlyPaymentStatus::Payed) {
            return;
        }

        $this->forceFill([
            'status' => EmployeeMonthlyPaymentStatus::Wrong,
            'is_paid' => false,
            'paid_at' => null,
        ])->save();
    }

    /** @deprecated Use markPayed() */
    public function markPaid(): void
    {
        $this->markPayed();
    }

    /**
     * @param  array{gross: float, npd: float, sodra_employee: float, sodra_employer?: float, gpm: float, net: float}  $tax
     */
    public function applyTaxSnapshot(array $tax): void
    {
        $this->forceFill([
            'gross_amount' => $tax['gross'],
            'npd_amount' => $tax['npd'],
            'sodra_employee_amount' => $tax['sodra_employee'],
            'sodra_employer_amount' => $tax['sodra_employer'] ?? null,
            'gpm_amount' => $tax['gpm'],
            'net_amount' => $tax['net'],
        ]);
    }
}
