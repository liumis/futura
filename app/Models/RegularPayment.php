<?php

namespace App\Models;

use App\Enums\RegularPaymentPeriodicity;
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
        'payee',
        'periodicity',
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
            'periodicity' => RegularPaymentPeriodicity::class,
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
        static::saved(function (RegularPayment $payment): void {
            RegularPaymentSchedule::sync($payment);
        });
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
