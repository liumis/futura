<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Customer\Resources\Reservations\ReservationResource as CustomerReservationResource;
use App\Models\Order;
use App\Models\Product;
use App\Models\Reservation;
use App\Models\User;
use App\Notifications\ReservationCancelledNotification;
use App\Notifications\ReservationCreatedNotification;
use App\Notifications\ReservationReadyNotification;
use App\Support\CustomerVisibleStock;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ReservationService
{
    public const READY_HOLD_DAYS = 7;

    /**
     * @param  array<string|int, mixed>  $amounts
     * @return array{order: array<int, int>, reservation: array<int, int>}
     */
    public function splitAmounts(array $amounts, ?Order $order = null): array
    {
        $normalized = OrderResource::normalizeAmounts($amounts);
        $productIds = array_keys($normalized);
        $stocks = $productIds === []
            ? collect()
            : Product::query()->whereIn('id', $productIds)->pluck('current_amount', 'id');
        $upcoming = UpcomingStock::byProductIds($productIds);

        $orderAmounts = [];
        $reservation = [];

        foreach ($normalized as $productId => $amount) {
            $stock = max(0, (int) ($stocks[$productId] ?? 0) + OrderResource::reservedAmountOnOrder($order, (int) $productId));
            $upcomingAmount = max(0, (int) ($upcoming[$productId]['amount'] ?? 0));
            if (CustomerVisibleStock::isCustomerViewer()) {
                $amount = min($amount, CustomerVisibleStock::orderableItems($stock + $upcomingAmount));
            }
            $orderAmount = min($amount, $stock);
            $reservationAmount = min(max(0, $amount - $orderAmount), $upcomingAmount);

            if ($orderAmount > 0) {
                $orderAmounts[$productId] = $orderAmount;
            }

            if ($reservationAmount > 0) {
                $reservation[$productId] = $reservationAmount;
            }
        }

        return [
            'order' => $orderAmounts,
            'reservation' => $reservation,
        ];
    }

    /**
     * @param  array<string|int, mixed>|null  $amounts
     * @return array{order: Order|null, reservation: Reservation|null}
     */
    public function finalizeCustomerSubmission(Order $order, ?array $amounts = null): array
    {
        $reservation = $this->splitSubmittedOrder($order, $amounts);
        $order->refresh();
        $order->loadCount('orderItems');

        if ((int) $order->order_items_count > 0 || $reservation === null) {
            if ($order->status !== OrderStatus::Pending) {
                $order->update(['status' => OrderStatus::Pending]);
            }

            return [
                'order' => $order->fresh(),
                'reservation' => $reservation,
            ];
        }

        $order->delete();

        return [
            'order' => null,
            'reservation' => $reservation,
        ];
    }

    /**
     * Split a submitted customer order into in-stock lines and an upcoming reservation.
     *
     * @param  array<string|int, mixed>|null  $amounts
     */
    public function splitSubmittedOrder(Order $order, ?array $amounts = null): ?Reservation
    {
        $order->loadMissing(['orderItems', 'user']);

        if ($amounts === null) {
            $amounts = $order->orderItems->pluck('amount', 'product_id')->all();
        }

        $split = $this->splitAmounts($amounts, $order);

        OrderResource::syncOrderItemsFromAmounts($order, $split['order']);
        OrderResource::recalculateOrderAmount($order->fresh());

        if ($split['reservation'] === []) {
            return null;
        }

        $user = $order->user;
        if (! $user instanceof User) {
            return null;
        }

        return $this->createForUser(
            $user,
            $split['reservation'],
            $order->warehouse_comment,
        );
    }

    /**
     * @param  array<string|int, mixed>  $amounts
     * @return array<int, int>
     */
    public function reservableAmounts(array $amounts, ?Order $order = null): array
    {
        $normalized = OrderResource::normalizeAmounts($amounts);
        $productIds = array_keys($normalized);
        $stocks = $productIds === []
            ? collect()
            : Product::query()->whereIn('id', $productIds)->pluck('current_amount', 'id');
        $upcoming = UpcomingStock::byProductIds($productIds);
        $reservable = [];

        foreach ($normalized as $productId => $amount) {
            $stock = max(0, (int) ($stocks[$productId] ?? 0) + OrderResource::reservedAmountOnOrder($order, (int) $productId));
            $upcomingAmount = max(0, (int) ($upcoming[$productId]['amount'] ?? 0));
            $available = $stock + $upcomingAmount;

            if (CustomerVisibleStock::isCustomerViewer()) {
                $available = CustomerVisibleStock::orderableItems($available);
            }

            $amount = min($amount, $available);

            if ($amount > 0) {
                $reservable[$productId] = $amount;
            }
        }

        return $reservable;
    }

    /**
     * @param  array<int, int>  $amounts
     */
    public function createForUser(User $user, array $amounts, ?string $comment = null): Reservation
    {
        $reservation = DB::transaction(function () use ($user, $amounts, $comment): Reservation {
            $reservation = Reservation::query()->create([
                'user_id' => $user->id,
                'status' => ReservationStatus::Reserved,
                'amount' => 0,
                'warehouse_comment' => filled($comment) ? trim((string) $comment) : null,
            ]);

            foreach ($amounts as $productId => $amount) {
                if ((int) $amount <= 0) {
                    continue;
                }

                $reservation->items()->create([
                    'product_id' => (int) $productId,
                    'amount' => (int) $amount,
                    'held_amount' => 0,
                ]);
            }

            $this->recalculateAmount($reservation->fresh(['items.product.color.collection', 'user.customerLevel']));

            return $reservation->fresh(['items']) ?? $reservation;
        });

        $this->holdAvailableStock($reservation);
        $this->markReadyIfStockAvailable($reservation->fresh(['items']) ?? $reservation);

        $reservation = $reservation->fresh(['items', 'user']) ?? $reservation;
        ReservationNotifier::created($reservation);
        $this->notifyCreatedIfWaiting($reservation);

        return $reservation;
    }

    public function holdAvailableStock(Reservation $reservation): void
    {
        DB::transaction(function () use ($reservation): void {
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->first();

            if (! $locked instanceof Reservation || $locked->statusEnum() !== ReservationStatus::Reserved) {
                return;
            }

            $locked->loadMissing('items');

            foreach ($locked->items as $item) {
                if (! $item instanceof \App\Models\ReservationItem) {
                    continue;
                }

                $needed = max(0, (int) $item->amount - (int) $item->held_amount);
                if ($needed <= 0) {
                    continue;
                }

                $product = Product::query()->whereKey($item->product_id)->lockForUpdate()->first();
                if ($product === null) {
                    continue;
                }

                $hold = min($needed, max(0, (int) $product->current_amount));
                if ($hold <= 0) {
                    continue;
                }

                $product->update([
                    'current_amount' => (int) $product->current_amount - $hold,
                ]);
                $item->update([
                    'held_amount' => (int) $item->held_amount + $hold,
                ]);
            }
        });
    }

    public function fulfillReady(): int
    {
        $ready = 0;

        $reservations = Reservation::query()
            ->with(['items', 'user'])
            ->where('status', ReservationStatus::Reserved)
            ->orderBy('id')
            ->get();

        foreach ($reservations as $reservation) {
            $this->holdAvailableStock($reservation);

            if ($this->markReadyIfStockAvailable($reservation)) {
                $ready++;
            }
        }

        return $ready;
    }

    public function markReadyIfStockAvailable(Reservation $reservation): bool
    {
        return (bool) DB::transaction(function () use ($reservation): bool {
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->first();

            if (! $locked instanceof Reservation || $locked->statusEnum() !== ReservationStatus::Reserved) {
                return false;
            }

            $locked->loadMissing(['items', 'user']);

            foreach ($locked->items as $item) {
                if (! $item instanceof \App\Models\ReservationItem) {
                    continue;
                }

                $needed = max(0, (int) $item->amount - (int) $item->held_amount);
                $product = Product::query()->whereKey($item->product_id)->lockForUpdate()->first();
                if ($product === null || (int) $product->current_amount < $needed) {
                    return false;
                }
            }

            foreach ($locked->items as $item) {
                if (! $item instanceof \App\Models\ReservationItem) {
                    continue;
                }

                $needed = max(0, (int) $item->amount - (int) $item->held_amount);
                $product = Product::query()->whereKey($item->product_id)->lockForUpdate()->first();
                if ($product === null) {
                    return false;
                }

                if ($needed > 0) {
                    $product->update([
                        'current_amount' => max(0, (int) $product->current_amount - $needed),
                    ]);
                }

                $item->update([
                    'held_amount' => (int) $item->amount,
                ]);
            }

            $readyAt = now();
            $locked->forceFill([
                'status' => ReservationStatus::Ready,
                'ready_at' => $readyAt,
                'expires_at' => $readyAt->copy()
                    ->timezone((string) config('app.display_timezone', 'Europe/Vilnius'))
                    ->addDays(self::READY_HOLD_DAYS)
                    ->utc(),
            ])->save();

            $this->notifyReady($locked->fresh(['user', 'items']) ?? $locked);

            return true;
        });
    }

    public function convertToPending(Reservation $reservation, ?User $actor = null, ?string $comment = null): Order
    {
        $order = DB::transaction(function () use ($reservation, $actor, $comment): Order {
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->first();

            if (! $locked instanceof Reservation || ! $locked->isCustomerConfirmable()) {
                throw new RuntimeException('This reservation can no longer be confirmed.');
            }

            if ($actor !== null && (int) $actor->id !== (int) $locked->user_id) {
                throw new RuntimeException('This reservation can no longer be confirmed.');
            }

            $locked->loadMissing('items');
            $amounts = $locked->items->pluck('amount', 'product_id')->all();
            $warehouseComment = $comment !== null
                ? (filled($comment) ? trim($comment) : null)
                : $locked->warehouse_comment;

            $order = Order::query()->create([
                'name' => '',
                'status' => OrderStatus::Pending,
                'stock_reserved' => true,
                'amount' => 0,
                'shipping_cost' => 0,
                'order_date' => now(),
                'user_id' => $locked->user_id,
                'reservation_id' => $locked->id,
                'package_id' => OrderResource::packageIdFromAmounts($amounts),
                'warehouse_comment' => $warehouseComment,
                'customer_courier' => false,
                'pallet_count' => null,
            ]);

            foreach ($amounts as $productId => $amount) {
                $order->orderItems()->create([
                    'product_id' => (int) $productId,
                    'amount' => (int) $amount,
                ]);
            }

            OrderResource::recalculateOrderAmount($order->fresh());

            $locked->forceFill([
                'status' => ReservationStatus::Converted,
                'order_id' => $order->id,
                'converted_at' => now(),
                'warehouse_comment' => $warehouseComment,
            ])->save();

            return $order->fresh(['orderItems', 'user']) ?? $order;
        });

        OrderNotifier::created($order);

        return $order;
    }

    public function cancel(Reservation $reservation, bool $notifyCustomer = true): void
    {
        DB::transaction(function () use ($reservation, $notifyCustomer): void {
            $locked = Reservation::query()->whereKey($reservation->id)->lockForUpdate()->first();

            if (! $locked instanceof Reservation || ! $locked->isOpen()) {
                return;
            }

            $locked->loadMissing(['items', 'user']);

            foreach ($locked->items as $item) {
                if (! $item instanceof \App\Models\ReservationItem) {
                    continue;
                }

                $restore = (int) $item->held_amount;
                if ($restore <= 0 && $locked->statusEnum() === ReservationStatus::Ready) {
                    $restore = (int) $item->amount;
                }

                if ($restore <= 0) {
                    continue;
                }

                $product = Product::query()->whereKey($item->product_id)->lockForUpdate()->first();
                if ($product === null) {
                    continue;
                }

                $product->update([
                    'current_amount' => (int) $product->current_amount + $restore,
                ]);
                $item->update(['held_amount' => 0]);
            }

            $locked->forceFill([
                'status' => ReservationStatus::Cancelled,
                'cancelled_at' => now(),
            ])->save();

            if ($notifyCustomer) {
                $this->notifyCancelled($locked->fresh(['user']) ?? $locked);
            }
        });
    }

    public function cancelExpired(): int
    {
        $cancelled = 0;

        $reservations = Reservation::query()
            ->where('status', ReservationStatus::Ready)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->get();

        foreach ($reservations as $reservation) {
            $this->cancel($reservation, notifyCustomer: true);
            $cancelled++;
        }

        return $cancelled;
    }

    public function recalculateAmount(Reservation $reservation): void
    {
        $reservation->loadMissing(['items.product.productType', 'items.product.color.collection', 'user.customerLevel']);
        $user = $reservation->user;
        $customerLevelId = $user instanceof User ? $user->customer_level_id : null;
        $total = 0.0;

        foreach ($reservation->items as $item) {
            if (! $item instanceof \App\Models\ReservationItem) {
                continue;
            }

            $product = $item->product;
            if (! $product instanceof Product) {
                continue;
            }

            $amount = (int) $item->amount;

            if ($product->isCatalog()) {
                $total += OrderResource::catalogLineTotal($product->collectionUnitPrice(), $amount);

                continue;
            }

            $unit = (float) OrderResource::unitPriceForCollection($product->color?->collection, $customerLevelId);
            $total += OrderResource::lineTotal($unit, $product->name, $amount);
        }

        $reservation->forceFill(['amount' => round($total, 2)])->save();
    }

    private function notifyCreatedIfWaiting(Reservation $reservation): void
    {
        if ($reservation->statusEnum() !== ReservationStatus::Reserved) {
            return;
        }

        $user = $reservation->user;
        if (! $user instanceof User || blank($user->email)) {
            return;
        }

        $user->notify(new ReservationCreatedNotification(
            reservationId: (int) $reservation->id,
            reservationUrl: CustomerReservationResource::getUrl('index', panel: 'customer'),
            totalFormatted: Money::format($reservation->amount),
            expectedArrival: $reservation->expectedArrivalLabel(),
        ));
    }

    private function notifyReady(Reservation $reservation): void
    {
        $user = $reservation->user;
        if (! $user instanceof User || blank($user->email)) {
            return;
        }

        $expires = $reservation->expires_at !== null
            ? \Illuminate\Support\Carbon::parse($reservation->expires_at)
                ->timezone((string) config('app.display_timezone', 'Europe/Vilnius'))
                ->format('Y-m-d H:i')
            : '—';

        $user->notify(new ReservationReadyNotification(
            reservationId: (int) $reservation->id,
            reservationUrl: CustomerReservationResource::getUrl('index', panel: 'customer'),
            expiresAt: $expires,
            totalFormatted: Money::format($reservation->amount),
        ));
    }

    private function notifyCancelled(Reservation $reservation): void
    {
        $user = $reservation->user;
        if (! $user instanceof User || blank($user->email)) {
            return;
        }

        $user->notify(new ReservationCancelledNotification(
            reservationId: (int) $reservation->id,
            totalFormatted: Money::format($reservation->amount),
        ));
    }
}
