<?php

namespace App\Models;

use App\Enums\ReservationStatus;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Services\OrderPackageCalculator;
use App\Services\UpcomingStock;
use App\Support\DateFormats;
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

    /**
     * @return BelongsTo<User, $this>
     */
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

    public function itemCount(): int
    {
        $this->loadMissing('items');

        return (int) $this->items->sum('amount');
    }

    public function palletCount(): int
    {
        $items = $this->itemCount();
        if ($items <= 0) {
            return 0;
        }

        $amounts = $this->items->pluck('amount', 'product_id')->all();
        $packageId = OrderResource::packageIdFromAmounts($amounts);
        $package = filled($packageId) ? Package::query()->find($packageId) : null;
        $itemsOnPalette = OrderPackageCalculator::resolveItemsOnPalette($package);

        return max(1, (int) ceil($items / max(1, $itemsOnPalette)));
    }

    public function reservedUntilLabel(): string
    {
        if ($this->statusEnum() !== ReservationStatus::Ready || $this->expires_at === null) {
            return '—';
        }

        $expiresAt = \Illuminate\Support\Carbon::parse($this->expires_at);
        $seconds = $expiresAt->getTimestamp() - now()->getTimestamp();

        if ($seconds <= 0) {
            return 'Expired';
        }

        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        if ($days > 0 && $hours > 0) {
            return $days.' d '.$hours.' h';
        }

        if ($days > 0) {
            return $days.' d';
        }

        if ($hours > 0 && $minutes > 0) {
            return $hours.' h '.$minutes.' min';
        }

        if ($hours > 0) {
            return $hours.' h';
        }

        if ($minutes > 0) {
            return $minutes.' min';
        }

        return '< 1 min';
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

    /**
     * @return list<array{collection: string, color: string, product_code: string, size: string, amount: int, availability: string, unit_price: float, line_total: float}>
     */
    public function lineItemsSummary(): array
    {
        $this->loadMissing(['items.product.productType', 'items.product.color.collection', 'user']);
        $user = $this->user;
        $customerLevelId = $user instanceof User ? $user->customer_level_id : null;
        $arrivals = UpcomingStock::arrivalsByProductIds(
            $this->items->pluck('product_id')->all(),
        );
        $lines = [];

        foreach ($this->items as $item) {
            if (! $item instanceof ReservationItem) {
                continue;
            }

            $product = $item->product;
            $amount = (int) $item->amount;
            $availability = $this->itemAvailabilityLabel($item, $arrivals[(int) $item->product_id] ?? null);

            if (! $product instanceof Product) {
                $lines[] = [
                    'collection' => '—',
                    'color' => '—',
                    'product_code' => '#'.$item->product_id,
                    'size' => '—',
                    'amount' => $amount,
                    'availability' => $availability,
                    'unit_price' => 0.0,
                    'line_total' => 0.0,
                ];

                continue;
            }

            if ($product->isCatalog()) {
                $unit = $product->collectionUnitPrice();
                $lines[] = [
                    'collection' => $product->productType->name,
                    'color' => $product->name ?? '—',
                    'product_code' => $product->oldSystemCode(),
                    'size' => '—',
                    'amount' => $amount,
                    'availability' => $availability,
                    'unit_price' => $unit,
                    'line_total' => OrderResource::catalogLineTotal($unit, $amount),
                ];

                continue;
            }

            $collection = $product->color?->collection;
            $unit = $collection !== null
                ? (float) OrderResource::unitPriceForCollection($collection, $customerLevelId)
                : 0.0;
            $color = $product->color;

            $lines[] = [
                'collection' => $collection->name,
                'color' => $color !== null
                    ? sprintf('%s (%s)', $color->color_name, $color->color_code)
                    : '—',
                'product_code' => $product->oldSystemCode(),
                'size' => $product->name ?? '—',
                'amount' => $amount,
                'availability' => $availability,
                'unit_price' => $unit,
                'line_total' => OrderResource::lineTotal($unit, $product->name, $amount),
            ];
        }

        return $lines;
    }

    public function productsSummary(): string
    {
        return collect($this->lineItemsSummary())
            ->map(function (array $line): string {
                $label = trim($line['product_code'].' × '.$line['amount']);
                if ($line['availability'] !== '' && $line['availability'] !== 'In stock') {
                    $label .= ' · '.$line['availability'];
                }

                return $label;
            })
            ->filter()
            ->implode(', ');
    }

    public function expectedArrivalLabel(): ?string
    {
        $this->loadMissing('items');
        $waitingIds = [];

        foreach ($this->items as $item) {
            if (! $item instanceof ReservationItem) {
                continue;
            }

            if ((int) $item->held_amount < (int) $item->amount) {
                $waitingIds[] = (int) $item->product_id;
            }
        }

        if ($waitingIds === []) {
            return null;
        }

        $dates = array_values(array_filter(
            UpcomingStock::arrivalsByProductIds($waitingIds),
            fn (?string $date): bool => filled($date),
        ));

        if ($dates === []) {
            return null;
        }

        sort($dates);

        $label = DateFormats::arrival($dates[0]);

        return $label !== '' ? $label : null;
    }

    private function itemAvailabilityLabel(ReservationItem $item, ?string $arrival): string
    {
        $amount = (int) $item->amount;
        $held = (int) $item->held_amount;

        if ($amount > 0 && $held >= $amount) {
            return 'In stock';
        }

        $date = DateFormats::arrival(is_string($arrival) ? $arrival : null);
        $waiting = max(0, $amount - $held);

        if ($held > 0) {
            $label = $held.' in stock · '.$waiting.' incoming';

            return $date !== '' ? $label.' · '.$date : $label;
        }

        return $date !== '' ? 'Out of stock · '.$date : 'Out of stock';
    }
}
