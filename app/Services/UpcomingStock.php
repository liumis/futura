<?php

namespace App\Services;

use App\Enums\CargoStatus;
use App\Enums\ReservationStatus;
use App\Models\CargoItem;
use App\Models\ReservationItem;

class UpcomingStock
{
    /**
     * @param  array<int, int|string>  $productIds
     * @return array<int, array{amount: int, estimated_arrival: string|null}>
     */
    public static function byProductIds(array $productIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $productIds)));
        if ($ids === []) {
            return [];
        }

        $upcoming = [];

        $rows = CargoItem::query()
            ->selectRaw('cargo_items.product_id as product_id, SUM(cargo_items.amount) as amount, MIN(cargos.estimated_arrival) as estimated_arrival')
            ->join('cargos', 'cargos.id', '=', 'cargo_items.cargo_id')
            ->whereIn('cargo_items.product_id', $ids)
            ->where('cargos.status', '!=', CargoStatus::Received->value)
            ->groupBy('cargo_items.product_id')
            ->get();

        foreach ($rows as $row) {
            $estimatedArrival = $row->getAttribute('estimated_arrival');
            $upcoming[(int) $row->getAttribute('product_id')] = [
                'amount' => (int) $row->getAttribute('amount'),
                'estimated_arrival' => is_string($estimatedArrival) ? $estimatedArrival : null,
            ];
        }

        $held = self::heldUpcomingByProductIds($ids);

        foreach ($upcoming as $productId => $row) {
            $upcoming[$productId]['amount'] = max(0, (int) $row['amount'] - (int) ($held[$productId] ?? 0));
        }

        return $upcoming;
    }

    /**
     * @param  array<int, int|string>  $productIds
     * @return array<int, int>
     */
    public static function amountsByProductIds(array $productIds): array
    {
        $amounts = [];

        foreach (self::byProductIds($productIds) as $productId => $row) {
            $amounts[$productId] = (int) $row['amount'];
        }

        return $amounts;
    }

    /**
     * Earliest unreceived cargo arrival per product, including amounts already held on reservations.
     *
     * @param  array<int, int|string>  $productIds
     * @return array<int, string|null>
     */
    public static function arrivalsByProductIds(array $productIds): array
    {
        $arrivals = [];

        foreach (self::byProductIds($productIds) as $productId => $row) {
            $arrivals[$productId] = $row['estimated_arrival'] ?? null;
        }

        $ids = array_values(array_unique(array_map('intval', $productIds)));
        $missing = array_values(array_filter(
            $ids,
            fn (int $productId): bool => ! array_key_exists($productId, $arrivals),
        ));

        if ($missing === []) {
            return $arrivals;
        }

        $rows = CargoItem::query()
            ->selectRaw('cargo_items.product_id as product_id, MIN(cargos.estimated_arrival) as estimated_arrival')
            ->join('cargos', 'cargos.id', '=', 'cargo_items.cargo_id')
            ->whereIn('cargo_items.product_id', $missing)
            ->where('cargos.status', '!=', CargoStatus::Received->value)
            ->groupBy('cargo_items.product_id')
            ->get();

        foreach ($rows as $row) {
            $estimatedArrival = $row->getAttribute('estimated_arrival');
            $arrivals[(int) $row->getAttribute('product_id')] = is_string($estimatedArrival) ? $estimatedArrival : null;
        }

        return $arrivals;
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    public static function heldUpcomingByProductIds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $held = [];

        $rows = ReservationItem::query()
            ->selectRaw('reservation_items.product_id as product_id, SUM(reservation_items.amount - reservation_items.held_amount) as amount')
            ->join('reservations', 'reservations.id', '=', 'reservation_items.reservation_id')
            ->whereIn('reservation_items.product_id', $productIds)
            ->where('reservations.status', ReservationStatus::Reserved->value)
            ->groupBy('reservation_items.product_id')
            ->get();

        foreach ($rows as $row) {
            $held[(int) $row->getAttribute('product_id')] = (int) $row->getAttribute('amount');
        }

        return $held;
    }
}
