<?php

namespace App\Services;

use App\Enums\CargoStatus;
use App\Filament\Admin\Support\QuantityTableSummaries;
use App\Models\Cargo;
use App\Models\CargoItem;
use App\Models\Product;
use App\Support\DateFormats;

/**
 * Unreceived factory-order meters, grouped by shipment, for Current stock.
 */
final class IncomingStock
{
    /**
     * @param  list<array{id: int, label: string, status: string, eta: string|null}>  $shipments
     * @param  array<int, array<int, float>>  $metersByProduct  product id => cargo id => meters
     */
    public function __construct(
        private array $shipments,
        private array $metersByProduct,
    ) {}

    public static function load(): self
    {
        $cargos = Cargo::query()
            ->where('status', '!=', CargoStatus::Received->value)
            ->with(['cargoItems.product.productType'])
            ->orderByRaw('estimated_arrival is null')
            ->orderBy('estimated_arrival')
            ->orderBy('id')
            ->get();

        $shipments = [];
        $metersByProduct = [];
        $usedLabels = [];

        foreach ($cargos as $cargo) {
            if (! $cargo instanceof Cargo) {
                continue;
            }

            $cargoMeters = [];

            foreach ($cargo->cargoItems as $item) {
                if (! $item instanceof CargoItem) {
                    continue;
                }

                $product = $item->product;
                if (! $product instanceof Product) {
                    continue;
                }

                $size = $product->sizeMeters();
                if ($size === null) {
                    continue;
                }

                $meters = round(((int) $item->amount) * $size, 3);
                if ($meters <= 0) {
                    continue;
                }

                $productId = (int) $product->id;
                $cargoMeters[$productId] = ($cargoMeters[$productId] ?? 0) + $meters;
            }

            if ($cargoMeters === []) {
                continue;
            }

            $cargoId = (int) $cargo->id;
            $label = self::shipmentLabel($cargo, $usedLabels);
            $usedLabels[$label] = true;

            $status = $cargo->status instanceof CargoStatus
                ? ($cargo->status->getLabel() ?? $cargo->status->value)
                : (string) $cargo->status;

            $shipments[] = [
                'id' => $cargoId,
                'label' => $label,
                'status' => $status,
                'eta' => filled($cargo->estimated_arrival)
                    ? DateFormats::arrival($cargo->estimated_arrival)
                    : null,
            ];

            foreach ($cargoMeters as $productId => $meters) {
                $metersByProduct[$productId][$cargoId] = round($meters, 3);
            }
        }

        return new self($shipments, $metersByProduct);
    }

    /**
     * @return list<array{id: int, label: string, status: string, eta: string|null}>
     */
    public function shipments(): array
    {
        return $this->shipments;
    }

    public function metersFor(int $productId, int $cargoId): float
    {
        return (float) ($this->metersByProduct[$productId][$cargoId] ?? 0);
    }

    public function metersOrNull(int $productId, int $cargoId): ?float
    {
        $meters = $this->metersFor($productId, $cargoId);

        return $meters > 0 ? $meters : null;
    }

    public function totalMetersFor(int $productId): float
    {
        $total = 0.0;

        foreach ($this->metersByProduct[$productId] ?? [] as $meters) {
            $total += (float) $meters;
        }

        return round($total, 3);
    }

    public function totalMetersOrNull(int $productId): ?float
    {
        $meters = $this->totalMetersFor($productId);

        return $meters > 0 ? $meters : null;
    }

    /**
     * @param  iterable<int, mixed>  $productIds
     */
    public function totalMetersForProducts(iterable $productIds, ?int $cargoId = null): float
    {
        $total = 0.0;

        foreach ($productIds as $productId) {
            $id = (int) $productId;
            $total += $cargoId === null
                ? $this->totalMetersFor($id)
                : $this->metersFor($id, $cargoId);
        }

        return round($total, 3);
    }

    public static function formatMeters(?float $meters): string
    {
        if ($meters === null || $meters <= 0) {
            return '';
        }

        return QuantityTableSummaries::formatMeters($meters);
    }

    /**
     * @param  array<string, true>  $usedLabels
     */
    private static function shipmentLabel(Cargo $cargo, array $usedLabels): string
    {
        $tracking = trim((string) ($cargo->tracking ?? ''));
        $trackingNumber = trim((string) ($cargo->tracking_number ?? ''));
        $label = $tracking !== '' ? $tracking : ($trackingNumber !== '' ? $trackingNumber : 'Factory order #'.$cargo->id);

        if (isset($usedLabels[$label])) {
            return $label.' #'.$cargo->id;
        }

        return $label;
    }
}
