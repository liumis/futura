<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RegularPaymentPeriod extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'regular_payment_id',
        'period_key',
        'due_on',
        'amount',
        'note',
        'recorded_at',
        'paid_at',
        'notified_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'due_on' => 'date',
            'amount' => 'decimal:2',
            'recorded_at' => 'datetime',
            'paid_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<RegularPayment, $this>
     */
    public function regularPayment(): BelongsTo
    {
        return $this->belongsTo(RegularPayment::class);
    }

    public function dueDateString(): ?string
    {
        $due = $this->due_on;

        if ($due === null || $due === '') {
            return null;
        }

        if ($due instanceof \DateTimeInterface) {
            return $due->format('Y-m-d');
        }

        return substr((string) $due, 0, 10);
    }

    public function needsAmount(): bool
    {
        $payment = $this->regularPayment;

        return $payment instanceof RegularPayment
            && ! $payment->fixed_price
            && $this->amount === null;
    }

    public function record(?float $amount, ?string $note, bool $paid): void
    {
        $payment = $this->regularPayment;
        $resolved = $amount;

        if ($resolved === null && $payment instanceof RegularPayment && $payment->fixed_price) {
            $resolved = $payment->amount !== null ? (float) $payment->amount : null;
        }

        $this->forceFill([
            'amount' => $resolved,
            'note' => filled($note) ? $note : null,
            'recorded_at' => now(),
            'paid_at' => $paid ? ($this->paid_at ?? now()) : null,
        ])->save();
    }
}
