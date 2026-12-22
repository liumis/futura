<?php

namespace App\Services;

use App\Filament\Admin\Resources\Cargos\CargoResource;
use App\Models\Cargo;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Product;
use Illuminate\Support\Collection as SupportCollection;

class FactoryOrderWindow
{
    /**
     * @param  array<string|int, mixed>  $amounts
     * @param  array<string|int, mixed>  $notes
     * @return list<array{
     *     product_id: int,
     *     code: string,
     *     description: string,
     *     amount: int,
     *     size_meters: float|null,
     *     qty_meters: float,
     *     note: string,
     *     color_stock_meters: float,
     *     recommended_meters: int,
     *     months: float|null,
     *     months_label: string|null,
     *     tooltip: string,
     *     is_low_stock: bool,
     *     on_order_meters: float
     * }>
     */
    public static function items(Cargo $cargo, array $amounts = [], array $notes = []): array
    {
        $cargo->loadMissing(['cargoItems.product.color.collection', 'cargoItems.product.color.products']);

        if ($amounts === []) {
            foreach ($cargo->cargoItems as $item) {
                if ((int) $item->amount > 0) {
                    $amounts[(string) $item->product_id] = (int) $item->amount;
                    $notes[(string) $item->product_id] = (string) ($item->notes ?? '');
                }
            }
        }

        $productIds = collect($amounts)
            ->filter(fn ($amount): bool => (int) $amount > 0)
            ->keys()
            ->map(fn ($productId): int => (int) $productId)
            ->unique()
            ->values()
            ->all();

        if ($productIds === []) {
            return [];
        }

        /** @var SupportCollection<int, Product> $products */
        $products = Product::query()
            ->with(['color.collection', 'color.products'])
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy('id');

        $colorIds = $products
            ->map(fn (Product $product): int => (int) ($product->color_id ?? 0))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $onOrderByColor = WarehouseOrderSuggester::onOrderMetersByColorIds($colorIds, (int) $cargo->id);
        $avgs = ColorReorderPolicy::monthlyAvgByColor(ColorReorderPolicy::TRAILING_MONTHS);
        $classes = ColorReorderPolicy::classifyAbc($avgs);

        $items = [];

        foreach ($productIds as $productId) {
            $product = $products->get($productId);
            if (! $product instanceof Product) {
                continue;
            }

            $colorModel = $product->color instanceof Color ? $product->color : null;
            $size = $product->sizeMeters();
            $amount = (int) ($amounts[(string) $productId] ?? $amounts[$productId] ?? 0);
            $colorId = (int) ($product->color_id ?? 0);
            $colorStockMeters = $colorId > 0 && $colorModel instanceof Color
                ? round((float) $colorModel->products
                    ->filter(fn ($row): bool => $row instanceof Product && ! $row->isCatalog())
                    ->sum(fn (Product $row): float => $row->stockMeters()), 3)
                : $product->stockMeters();
            $recommended = $colorModel instanceof Color ? (int) $colorModel->recommended_stock : 0;
            $onOrderMeters = $colorId > 0
                ? (float) ($onOrderByColor[$colorId] ?? 0.0)
                : 0.0;
            $position = $colorStockMeters + $onOrderMeters;
            $forecast = self::lineForecast(
                $colorModel,
                $product,
                $colorStockMeters,
                $onOrderMeters,
                $recommended,
                $avgs,
                $classes,
            );
            $qtyMeters = $size !== null && $size > 0 ? $amount * $size : (float) $amount;

            $items[] = [
                'product_id' => $productId,
                'code' => $product->oldSystemOrderCode(),
                'description' => $product->oldSystemDescription(),
                'amount' => $amount,
                'size_meters' => $size,
                'qty_meters' => $qtyMeters,
                'note' => trim((string) ($notes[(string) $productId] ?? $notes[$productId] ?? '')),
                'color_stock_meters' => $colorStockMeters,
                'recommended_meters' => $recommended,
                'months' => $forecast['months'],
                'months_label' => $forecast['months_label'],
                'tooltip' => $forecast['tooltip'],
                'is_low_stock' => $recommended > 0 && $position < $recommended,
                'on_order_meters' => $onOrderMeters,
            ];
        }

        usort(
            $items,
            fn (array $left, array $right): int => strcasecmp($left['code'], $right['code']),
        );

        return $items;
    }

    /**
     * @return array<int, string>
     */
    public static function addableProducts(Cargo $cargo, array $amounts = []): array
    {
        $supplierId = $cargo->supplier_id ? (int) $cargo->supplier_id : null;
        $allowed = CargoResource::productIdsForSupplier($supplierId);
        if ($allowed === []) {
            return [];
        }

        $taken = collect($amounts)
            ->filter(fn ($amount): bool => (int) $amount > 0)
            ->keys()
            ->map(fn ($productId): int => (int) $productId)
            ->all();

        $options = [];

        Product::query()
            ->with(['color.collection'])
            ->whereIn('id', $allowed)
            ->orderBy('product_code')
            ->get()
            ->each(function (Product $product) use (&$options, $taken): void {
                if (in_array((int) $product->id, $taken, true)) {
                    return;
                }

                $collection = $product->color?->collection instanceof Collection
                    ? trim((string) $product->color->collection->name)
                    : '';
                $label = trim(implode(' · ', array_filter([
                    $product->oldSystemOrderCode(),
                    $product->oldSystemDescription(),
                    $collection !== '' ? $collection : null,
                ])));

                $options[(int) $product->id] = $label !== '' ? $label : (string) $product->id;
            });

        return $options;
    }

    /**
     * Cover forecast used on the factory order screens.
     *
     * Months are (stock + incoming) / trailing monthly average.
     *
     * @param  array<int, float>  $avgs
     * @param  array<int, string>  $classes
     * @return array{months: float|null, avg: float, class: string, months_label: string|null, tooltip: string}
     */
    public static function lineForecast(
        ?Color $color,
        ?Product $product,
        float $stockMeters,
        float $onOrderMeters,
        int $limit,
        array $avgs,
        array $classes,
    ): array {
        $colorId = $color instanceof Color ? (int) $color->id : 0;
        $avg = $colorId > 0 ? (float) ($avgs[$colorId] ?? 0.0) : 0.0;
        $position = $stockMeters + $onOrderMeters;
        $months = $avg > 0 ? round($position / $avg, 1) : null;

        $rule = $color instanceof Color ? ColorReorderPolicy::findStockRule($color) : null;
        $class = is_array($rule) ? strtoupper(trim((string) ($rule['cls'] ?? ''))) : '';
        if (! in_array($class, ['A', 'B', 'C'], true)) {
            $class = $colorId > 0 ? (string) ($classes[$colorId] ?? 'C') : 'C';
        }

        $roll = $product instanceof Product ? $product->sizeMeters() : null;
        if (($roll === null || $roll <= 0) && is_array($rule) && isset($rule['roll']) && (float) $rule['roll'] > 0) {
            $roll = (float) $rule['roll'];
        }

        $description = $product instanceof Product
            ? $product->oldSystemDescription()
            : ($color instanceof Color ? trim((string) $color->color_name) : '');

        return [
            'months' => $months,
            'avg' => $avg,
            'class' => $class,
            'months_label' => self::formatMonths($months),
            'tooltip' => self::forecastTooltip($description, $class, $avg, $limit, $roll, $months),
        ];
    }

    public static function formatMonths(?float $months): ?string
    {
        if ($months === null) {
            return null;
        }

        return self::formatNumber($months).' MEN.';
    }

    public static function forecastTooltip(
        string $description,
        string $class,
        float $avg,
        int $limit,
        ?float $roll,
        ?float $months,
    ): string {
        $parts = [];
        $description = trim($description);
        if ($description !== '') {
            $parts[] = $description;
        }

        $parts[] = 'grupė '.$class.', vid. '.self::formatNumber($avg).' m/mėn.';

        if ($limit > 0) {
            $parts[] = 'limitas '.$limit.' m';
        }

        if ($roll !== null && $roll > 0) {
            $parts[] = 'ritinys '.self::formatNumber($roll).' m';
        }

        if ($months !== null) {
            $parts[] = 'užteks ~'.self::formatNumber($months).' mėn.';
        }

        return implode(' | ', $parts);
    }

    private static function formatNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.') ?: '0';
    }

    public static function rollsFromMeters(Product $product, mixed $meters): int
    {
        $size = $product->sizeMeters();
        $meterQty = max(0, (float) $meters);

        if ($size !== null && $size > 0) {
            return (int) round($meterQty / $size);
        }

        return (int) round($meterQty);
    }
}
