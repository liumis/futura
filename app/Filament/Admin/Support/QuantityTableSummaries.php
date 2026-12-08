<?php

namespace App\Filament\Admin\Support;

use App\Models\Product;
use App\Models\ProductReservation;
use App\Support\Money;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\Summarizers\Summarizer;
use Filament\Tables\Contracts\HasTable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shared Filament table footer totals for quantity / meters / EUR lists.
 */
final class QuantityTableSummaries
{
    public static function integerTotal(string $label = 'Total'): Sum
    {
        return Sum::make()
            ->label($label)
            ->numeric(decimalPlaces: 0);
    }

    public static function metersTotal(string $label = 'Total'): Summarizer
    {
        return Summarizer::make()
            ->label($label)
            ->using(function (mixed $livewire): string {
                $query = self::filteredQuery($livewire);
                if ($query === null) {
                    return self::formatMeters(0);
                }

                $total = 0.0;
                foreach ((clone $query)->with(self::eagerLoadsFor($query))->get() as $row) {
                    if (! $row instanceof Product && ! $row instanceof ProductReservation) {
                        continue;
                    }
                    $meters = self::metersFor($row);
                    if ($meters !== null) {
                        $total += $meters;
                    }
                }

                return self::formatMeters($total);
            });
    }

    public static function stockMetersSqlTotal(string $label = 'Total'): Summarizer
    {
        return Summarizer::make()
            ->label($label)
            ->using(function (mixed $livewire): string {
                $query = self::filteredQuery($livewire);
                if ($query === null) {
                    return self::formatMeters(0);
                }

                $sql = Product::stockMetersSqlExpression();
                $total = (float) (clone $query)->toBase()
                    ->selectRaw("COALESCE(SUM({$sql}), 0) as aggregate")
                    ->value('aggregate');

                return self::formatMeters($total);
            });
    }

    public static function euroTotal(string $label = 'Total'): Summarizer
    {
        return Summarizer::make()
            ->label($label)
            ->using(function (mixed $livewire): string {
                $query = self::filteredQuery($livewire);
                if ($query === null) {
                    return Money::format(0);
                }

                $total = 0.0;
                foreach ((clone $query)->with(self::eagerLoadsFor($query))->get() as $row) {
                    if (! $row instanceof Product && ! $row instanceof ProductReservation) {
                        continue;
                    }
                    $total += self::euroValueFor($row);
                }

                return Money::format(round($total, 2));
            });
    }

    private static function filteredQuery(mixed $livewire): ?Builder
    {
        if (! $livewire instanceof HasTable) {
            return null;
        }

        return $livewire->getFilteredSortedTableQuery();
    }

    /**
     * @return list<string>
     */
    private static function eagerLoadsFor(Builder $query): array
    {
        $model = $query->getModel();

        if ($model instanceof ProductReservation) {
            return ['product.productType', 'product.color.collection'];
        }

        if ($model instanceof Product) {
            return ['productType', 'color.collection'];
        }

        return [];
    }

    private static function metersFor(Product|ProductReservation $row): ?float
    {
        if ($row instanceof ProductReservation) {
            return $row->quantityMeters();
        }

        if ($row->sizeMeters() === null) {
            return null;
        }

        return $row->stockMeters();
    }

    private static function euroValueFor(Product|ProductReservation $row): float
    {
        if ($row instanceof ProductReservation) {
            $product = $row->product;
            if (! $product instanceof Product) {
                return 0.0;
            }

            $meters = $row->quantityMeters();
            if ($meters === null) {
                return max(0, (int) $row->quantity) * $product->collectionUnitCost();
            }

            return $meters * $product->collectionUnitCost();
        }

        $unitCost = $row->collectionUnitCost();

        if ($row->isCatalog() || $row->sizeMeters() === null) {
            return max(0, (int) $row->current_amount) * $unitCost;
        }

        return $row->stockMeters() * $unitCost;
    }

    public static function formatMeters(float $meters): string
    {
        return rtrim(rtrim(number_format($meters, 3, '.', ''), '0'), '.') ?: '0';
    }
}
