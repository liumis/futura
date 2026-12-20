<?php

namespace App\Models;

use App\Services\RegularPaymentSchedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class RegularPayment extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'contact_id',
        'interval_months',
        'due_day',
        'fixed_price',
        'amount',
        'starts_on',
        'ends_on',
        'notify_days_before',
        'notes',
        'is_active',
        'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'interval_months' => 'integer',
            'due_day' => 'integer',
            'fixed_price' => 'boolean',
            'amount' => 'decimal:2',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'notify_days_before' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (RegularPayment $payment): void {
            $payment->interval_months = max(1, (int) $payment->interval_months);
            $payment->due_day = $payment->resolvedDueDay();
        });

        static::saved(function (RegularPayment $payment): void {
            RegularPaymentSchedule::sync($payment);
        });
    }

    public function resolvedDueDay(): int
    {
        $day = (int) $this->due_day;
        if ($day >= 1 && $day <= 31) {
            return $day;
        }

        $start = $this->starts_on;
        if ($start instanceof \DateTimeInterface) {
            return (int) $start->format('j');
        }

        if (is_string($start) && preg_match('/^\d{4}-\d{2}-(\d{2})/', $start, $matches) === 1) {
            return max(1, min(31, (int) $matches[1]));
        }

        return 1;
    }

    public function intervalLabel(): string
    {
        $months = max(1, (int) $this->interval_months);

        return $months === 1 ? 'Every month' : 'Every '.$months.' months';
    }

    /**
     * @return HasMany<RegularPaymentPeriod, $this>
     */
    public function periods(): HasMany
    {
        return $this->hasMany(RegularPaymentPeriod::class)->orderBy('due_on');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function payeeName(): ?string
    {
        $contact = $this->contact;
        if (! $contact instanceof Contact) {
            return null;
        }

        $name = trim((string) $contact->company_name);

        return $name !== '' ? $name : null;
    }

    public function nextOpenPeriod(?Carbon $from = null): ?RegularPaymentPeriod
    {
        $fromDate = ($from ?? now())->copy()->startOfDay()->toDateString();

        $upcoming = $this->periods()
            ->whereNull('paid_at')
            ->whereDate('due_on', '>=', $fromDate)
            ->orderBy('due_on')
            ->first();

        if ($upcoming instanceof RegularPaymentPeriod) {
            return $upcoming;
        }

        $open = $this->periods()
            ->whereNull('paid_at')
            ->orderBy('due_on')
            ->first();

        return $open instanceof RegularPaymentPeriod ? $open : null;
    }
}
