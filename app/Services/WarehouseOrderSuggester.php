<?php

namespace App\Services;

use App\Enums\CargoStatus;
use App\Models\Collection as CollectionModel;
use App\Models\Color;
use App\Models\Product;
use App\Models\ProductType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Darbai_6-style auto order suggestions for a supplier warehouse order.
 *
 * Must order when (stock + on order) < limit.
 * Can-add when limit <= (stock + on order) <= canAdd (optional; not auto-selected).
 * Qty fills up to orderUpTo (min moq), rounded to roll length.
 */
class WarehouseOrderSuggester
{
    public const DEFAULT_NOTE = 'mark fault visible outside';

    /**
     * Must-order lines only (checked by default in Darbai), keyed by product id.
     *
     * @return array{amounts: array<int|string, int>, notes: array<int|string, string>, suggestions: list<array<string, mixed>>}
     */
    public static function mustOrderForSupplier(int $supplierId, ?int $excludeCargoId = null): array
    {
        $suggestions = self::suggestionsForSupplier($supplierId, $excludeCargoId);
        $must = array_values(array_filter(
            $suggestions,
            fn (array $row): bool => (bool) ($row['must'] ?? false),
        ));

        /** @var array<int|string, int> $amounts */
        $amounts = [];
        /** @var array<int|string, string> $notes */
        $notes = [];

        foreach ($must as $row) {
            if (! (bool) ($row['auto_checked'] ?? true)) {
                continue;
            }

            $productId = (string) $row['product_id'];
            $amounts[$productId] = (int) $row['amount_rolls'];
            $notes[$productId] = (string) $row['note'];
        }

        return [
            'amounts' => $amounts,
            'notes' => $notes,
            'suggestions' => $must,
        ];
    }

    /**
     * @return list<array{
     *     product_id: int,
     *     color_id: int,
     *     code: string,
     *     description: string,
     *     stock_meters: float,
     *     on_order_meters: float,
     *     recommended_meters: float,
     *     can_add_meters: float,
     *     months: float|null,
     *     must: bool,
     *     can_add: bool,
     *     auto_checked: bool,
     *     amount_rolls: int,
     *     amount_meters: float,
     *     note: string,
     *     roll: float
     * }>
     */
    public static function suggestionsForSupplier(int $supplierId, ?int $excludeCargoId = null): array
    {
        if ($supplierId <= 0) {
            return [];
        }

        ColorReorderPolicy::clearCache();

        $colors = Color::query()
            ->with(['collection', 'products.productType'])
            ->whereHas('collection', fn (Builder $query) => $query->where('supplier_id', $supplierId))
            ->whereHas('products.productType', fn (Builder $query) => $query->where('key', ProductType::KEY_ARTIFICIAL_LEATHER))
            ->get();

        if ($colors->isEmpty()) {
            return [];
        }

        $avgs = ColorReorderPolicy::monthlyAvgByColor(ColorReorderPolicy::TRAILING_MONTHS);
        $onOrderByColor = self::onOrderMetersByColorIds(
            $colors->pluck('id')->map(fn ($id): int => (int) $id)->all(),
            $excludeCargoId,
        );

        $policy = ColorReorderPolicy::policy();
        $overstockMonths = (float) ($policy['overstockMonths'] ?? 12);
        $moqDefault = (float) ($policy['moq'] ?? 300);

        $out = [];

        foreach ($colors as $color) {
            if (ColorReorderPolicy::isNoMark($color)) {
                continue;
            }

            $autoChecked = self::colorIsAutoChecked($color);

            $targets = self::targetsForColor($color, $avgs);
            $limit = (float) $targets['limit'];
            if ($limit <= 0) {
                continue;
            }

            /** @var Collection<int, Product> $products */
            $products = $color->products
                ->filter(fn ($product): bool => $product instanceof Product && ! $product->isCatalog())
                ->values();

            if ($products->isEmpty()) {
                continue;
            }

            $stockMeters = round((float) $products->sum(
                fn (Product $product): float => $product->stockMeters(),
            ), 3);
            $onOrderMeters = (float) ($onOrderByColor[(int) $color->id] ?? 0.0);
            $position = $stockMeters + $onOrderMeters;

            $must = $position < $limit;
            $canAdd = ! $must && $position <= (float) $targets['canAdd'];

            $avg = (float) ($targets['avg'] ?? 0.0);
            $orderMeters = self::orderMeters(
                $position,
                (float) $targets['orderUpTo'],
                (float) ($targets['moq'] ?? $moqDefault),
                (float) $targets['roll'],
            );

            if ($canAdd && $avg > 0 && (($position + $orderMeters) / $avg) > $overstockMonths) {
                $canAdd = false;
            }

            if (! $must && ! $canAdd) {
                continue;
            }

            $product = self::preferRollProduct($products, (float) $targets['roll']);
            if ($product === null) {
                continue;
            }

            $roll = (float) ($product->sizeMeters() ?: $targets['roll']);
            $roll = max(1.0, $roll);
            $amountRolls = max(1, (int) round($orderMeters / $roll));
            $months = $avg > 0 ? round($position / $avg, 1) : null;

            $relatedCollection = $color->collection;
            $collection = $relatedCollection instanceof CollectionModel
                ? trim((string) $relatedCollection->name)
                : '';
            $code = $product->oldSystemOrderCode();
            $colorCode = trim((string) ($color->color_code ?? ''));
            $colorName = trim((string) ($color->color_name ?? ''));
            $description = trim(implode(' ', array_filter([
                $collection,
                $colorCode !== '' && $colorName !== '' ? $colorCode.'-'.$colorName : ($colorName !== '' ? $colorName : $colorCode),
            ])));

            $out[] = [
                'product_id' => (int) $product->id,
                'color_id' => (int) $color->id,
                'code' => $code !== '' ? $code : (string) $product->id,
                'description' => $product->oldSystemDescription() ?: ($description !== '' ? $description : (string) ($product->product_code ?? '—')),
                'stock_meters' => $stockMeters,
                'on_order_meters' => $onOrderMeters,
                'recommended_meters' => $limit,
                'can_add_meters' => (float) $targets['canAdd'],
                'months' => $months,
                'must' => $must,
                'can_add' => $canAdd,
                'auto_checked' => $autoChecked,
                'amount_rolls' => $amountRolls,
                'amount_meters' => $amountRolls * $roll,
                'note' => self::DEFAULT_NOTE,
                'roll' => $roll,
            ];
        }

        usort($out, function (array $left, array $right): int {
            $canAddCmp = ((int) ($left['can_add'] ?? false)) <=> ((int) ($right['can_add'] ?? false));
            if ($canAddCmp !== 0) {
                return $canAddCmp;
            }

            $leftMonths = $left['months'];
            $rightMonths = $right['months'];
            if ($leftMonths === null && $rightMonths === null) {
                return strcasecmp($left['code'], $right['code']);
            }
            if ($leftMonths === null) {
                return -1;
            }
            if ($rightMonths === null) {
                return 1;
            }

            return $leftMonths <=> $rightMonths;
        });

        return $out;
    }

    /**
     * @param  array<int, float>  $avgs
     * @return array{limit: float, orderUpTo: float, canAdd: float, moq: float, roll: float, avg: float}
     */
    public static function targetsForColor(Color $color, array $avgs = []): array
    {
        $policy = ColorReorderPolicy::policy();
        $moq = (float) ($policy['moq'] ?? 300);
        $rule = ColorReorderPolicy::findStockRule($color);

        if (is_array($rule) && isset($rule['limit']) && (float) $rule['limit'] > 0) {
            $roll = max(1.0, (float) ($rule['roll'] ?? $policy['rollF'] ?? 25));
            $limit = (float) $rule['limit'];
            $orderUpTo = (float) ($rule['orderUpTo'] ?? $limit);
            $canAdd = (float) ($rule['canAdd'] ?? $limit);
            $avg = (float) ($rule['avg'] ?? $avgs[(int) $color->id] ?? 0.0);

            return [
                'limit' => $limit,
                'orderUpTo' => $orderUpTo,
                'canAdd' => $canAdd,
                'moq' => (float) ($rule['moq'] ?? $moq),
                'roll' => $roll,
                'avg' => $avg,
            ];
        }

        $avg = (float) ($avgs[(int) $color->id] ?? 0.0);
        $roll = self::resolveColorRoll($color, $policy);
        $co = $roll >= 30 ? 'V' : 'F';

        if ($avg > 0) {
            $computed = ColorReorderPolicy::computeFromSales($avg, 'C', $roll, $co);

            return [
                'limit' => (float) $computed['limit'],
                'orderUpTo' => (float) $computed['orderUpTo'],
                'canAdd' => (float) $computed['canAdd'],
                'moq' => $moq,
                'roll' => $roll,
                'avg' => $avg,
            ];
        }

        $limit = (float) ($color->recommended_stock ?? 0);
        $defaultRolls = (int) ($color->default_order ?? 0);
        $orderUpTo = $defaultRolls > 0
            ? max($limit, $defaultRolls * $roll)
            : $limit;

        return [
            'limit' => $limit,
            'orderUpTo' => $orderUpTo,
            'canAdd' => $limit,
            'moq' => $moq,
            'roll' => $roll,
            'avg' => 0.0,
        ];
    }

    public static function colorIsAutoChecked(Color $color): bool
    {
        if (! $color->auto_checked_order) {
            return false;
        }

        $collection = $color->collection;

        return ! ($collection instanceof CollectionModel) || (bool) $collection->auto_checked_order;
    }

    public static function orderMeters(float $position, float $orderUpTo, float $moq, float $roll): float
    {
        $roll = max(1.0, $roll);
        $need = max(0.0, $orderUpTo - $position);

        return max($moq, ColorReorderPolicy::ceilToRoll($need, $roll));
    }

    /**
     * @param  list<int>  $colorIds
     * @return array<int, float>
     */
    public static function onOrderMetersByColorIds(array $colorIds, ?int $excludeCargoId = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $colorIds))));
        if ($ids === []) {
            return [];
        }

        $driver = DB::connection()->getDriverName();
        $metersPerRoll = $driver === 'sqlite'
            ? "CAST(NULLIF(products.name, '') AS REAL)"
            : "CAST(NULLIF(products.name, '') AS DECIMAL(10,2))";

        $query = DB::table('cargo_items')
            ->selectRaw('products.color_id as color_id, SUM(cargo_items.amount * COALESCE('.$metersPerRoll.', 0)) as meters')
            ->join('cargos', 'cargos.id', '=', 'cargo_items.cargo_id')
            ->join('products', 'products.id', '=', 'cargo_items.product_id')
            ->whereIn('products.color_id', $ids)
            ->where('cargos.status', '!=', CargoStatus::Received->value)
            ->groupBy('products.color_id');

        if ($excludeCargoId !== null && $excludeCargoId > 0) {
            $query->where('cargos.id', '!=', $excludeCargoId);
        }

        $result = [];
        foreach ($query->get() as $row) {
            $result[(int) $row->color_id] = (float) $row->meters;
        }

        return $result;
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    public static function preferRollProduct(Collection $products, float $preferredRoll): ?Product
    {
        if ($products->isEmpty()) {
            return null;
        }

        $preferred = $products->first(
            fn (Product $product): bool => abs((float) ($product->sizeMeters() ?? 0) - $preferredRoll) < 0.01,
        );

        if ($preferred !== null) {
            return $preferred;
        }

        $thirty = $products->first(
            fn (Product $product): bool => abs((float) ($product->sizeMeters() ?? 0) - 30.0) < 0.01,
        );

        return $thirty
            ?? $products->sortByDesc(fn (Product $product): float => $product->stockMeters())->first();
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private static function resolveColorRoll(Color $color, array $policy): float
    {
        $sizes = [];
        foreach ($color->products as $product) {
            if (! $product instanceof Product) {
                continue;
            }
            $meters = $product->sizeMeters();
            if ($meters !== null && $meters > 0) {
                $sizes[] = $meters;
            }
        }

        if ($sizes !== []) {
            $counts = array_count_values(array_map(fn (float $m): string => (string) $m, $sizes));
            arsort($counts);
            $mode = (float) array_key_first($counts);
            if ($mode > 0) {
                return $mode;
            }
        }

        return (float) ($policy['rollF'] ?? 25);
    }
}
