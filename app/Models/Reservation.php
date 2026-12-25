<?php

namespace App\Models;

use App\Enums\ReservationStatus;
use Database\Factories\ReservationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Reservation extends Model
{
    /** @use HasFactory<ReservationFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'order_id',
        'status',
        'amount',
        'warehouse_comment',
        'ready_at',
        'expires_at',
        'converted_at',
        'cancelled_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ReservationStatus::class,
            'amount' => 'decimal:2',
            'ready_at' => 'datetime',
            'expires_at' => 'datetime',
            'converted_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReservationItem::class);
    }

    public function statusEnum(): ?ReservationStatus
    {
        return ReservationStatus::fromMixed($this->status);
    }

    public function isOpen(): bool
    {
        return $this->statusEnum()?->isOpen() ?? false;
    }

    public function isCustomerConfirmable(): bool
    {
        if ($this->statusEnum() !== ReservationStatus::Ready) {
            return false;
        }

        if ($this->expires_at === null) {
            return true;
        }

        return \Illuminate\Support\Carbon::parse($this->expires_at)->isFuture();
    }
}
