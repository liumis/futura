<?php

namespace App\Services;

use App\Enums\InvoiceLanguage;
use App\Models\Order;
use App\Models\Package;
use App\Models\ShippingSetting;

class OrderPackageCalculator
{
    /** Hard business max — over this per pallet is unsafe / complaint-prone. */
    public const MAX_ROLLS_PER_PALLET = 20;

    /**
     * @return array{
     *     items: int,
     *     packages: int,
     *     palletes: int,
     *     netto: float,
     *     brutto: float,
     *     plastic: float,
     *     cardboard_i: float,
     *     cardboard_ii: float,
     *     wood: float,
     *     weight_source: 'product'|'package'|'none',
     *     missing_weight_rolls: int
     * }
     */
    public static function calculate(Order $order, ?Package $package = null): array
    {
        $order->loadMissing(['orderItems.product']);
        $items = (int) $order->orderItems->sum('amount');

        if ($package === null) {
            $package = self::resolvePackage($order);
        }

        if ($items <= 0) {
            return self::emptyStats($items);
        }

        $packages = $items;
        $itemsOnPalette = self::resolveItemsOnPalette($package);
        $autoPalletes = max(1, (int) ceil($packages / max(1, $itemsOnPalette)));
        $override = $order->pallet_count;
        $palletes = (filled($override) && (int) $override > 0)
            ? (int) $override
            : ($package !== null ? $autoPalletes : 0);

        $wood = $package !== null
            ? $palletes * (float) $package->palette_weight
            : 0.0;

        $productBased = self::productBasedWeights($order);
        if ($productBased !== null) {
            return [
                'items' => $items,
                'packages' => $packages,
                'palletes' => $palletes,
                'netto' => round($productBased['netto'] + $wood, 3),
                'brutto' => round($productBased['brutto'] + $wood, 3),
                'plastic' => round($productBased['plastic'], 3),
                'cardboard_i' => round($productBased['cardboard_i'], 3),
                'cardboard_ii' => round($productBased['cardboard_ii'], 3),
                'wood' => round($wood, 3),
                'weight_source' => 'product',
                'missing_weight_rolls' => $productBased['missing_weight_rolls'],
            ];
        }

        if ($package === null) {
            return self::emptyStats($items);
        }

        $plastic = $packages * (float) $package->plastic_weight;
        $cardboardI = $packages * (float) $package->cardboard_i_weight;
        $cardboardII = $packages * (float) $package->cardboard_ii_weight;
        $brutto = ($packages * (float) $package->total_weight) + $wood;
        $netto = $brutto - $plastic - $cardboardI - $cardboardII;

        return [
            'items' => $items,
            'packages' => $packages,
            'palletes' => $palletes,
            'netto' => round($netto, 3),
            'brutto' => round($brutto, 3),
            'plastic' => round($plastic, 3),
            'cardboard_i' => round($cardboardI, 3),
            'cardboard_ii' => round($cardboardII, 3),
            'wood' => round($wood, 3),
            'weight_source' => 'package',
            'missing_weight_rolls' => $items,
        ];
    }

    /**
     * Prefer imported product weights (Svoriai kg/m + tube/box/bag) when enough lines have them.
     *
     * @return array{
     *     netto: float,
     *     brutto: float,
     *     plastic: float,
     *     cardboard_i: float,
     *     cardboard_ii: float,
     *     missing_weight_rolls: int
     * }|null
     */
    private static function productBasedWeights(Order $order): ?array
    {
        $fabric = 0.0;
        $tube = 0.0;
        $box = 0.0;
        $bag = 0.0;
        $weightedRolls = 0;
        $missingRolls = 0;

        foreach ($order->orderItems as $item) {
            $rolls = max(0, (int) $item->amount);
            if ($rolls <= 0) {
                continue;
            }

            $product = $item->product;
            $kgPerMeter = $product !== null ? (float) ($product->weight ?? 0) : 0.0;
            $meters = $product?->sizeMeters();

            if ($product === null || $kgPerMeter <= 0 || $meters === null || $meters <= 0) {
                $missingRolls += $rolls;

                continue;
            }

            $fabric += $kgPerMeter * $meters * $rolls;
            $tube += (float) ($product->tube_weight ?? 0) * $rolls;
            $box += (float) ($product->box_weight ?? 0) * $rolls;
            $bag += (float) ($product->bag_weight ?? 0) * $rolls;
            $weightedRolls += $rolls;
        }

        // Need product weights for the majority of rolls; otherwise keep package-profile math.
        if ($weightedRolls <= 0 || $weightedRolls < $missingRolls) {
            return null;
        }

        // Netto = fabric (+ tube as part of the roll). Brutto adds box/bag packing.
        $netto = $fabric + $tube;
        $brutto = $netto + $box + $bag;

        return [
            'netto' => $netto,
            'brutto' => $brutto,
            'plastic' => $bag,
            'cardboard_i' => $box,
            'cardboard_ii' => 0.0,
            'missing_weight_rolls' => $missingRolls,
        ];
    }

    /**
     * @param  array{
     *     items: int,
     *     packages: int,
     *     palletes: int,
     *     netto: float,
     *     brutto: float,
     *     plastic: float,
     *     cardboard_i: float,
     *     cardboard_ii: float,
     *     wood: float
     * }  $stats
     */
    public static function formatTrackingLine(
        Order $order,
        array $stats,
        InvoiceLanguage $language = InvoiceLanguage::English,
        ?string $packingSlipCode = null,
    ): ?string {
        if ($stats['items'] <= 0) {
            return null;
        }

        $t = InvoicePdfTranslator::bilingualStrings();
        $unit = $t['roll_unit'];
        $tracking = trim((string) ($packingSlipCode ?? $order->tracking_number ?? ''));

        $rolls = $tracking === ''
            ? sprintf('%d %s', $stats['items'], $unit)
            : sprintf('%s %d %s', $tracking, $stats['items'], $unit);

        // Legacy layout: "35 roll. Netto 1190 kg Brutto 1225 kg"
        return sprintf(
            '%s %s %s kg %s %s kg',
            $rolls,
            $t['netto'],
            self::formatKg($stats['netto']),
            $t['brutto'],
            self::formatKg($stats['brutto']),
        );
    }

    /**
     * @param  array{
     *     items: int,
     *     packages: int,
     *     palletes: int,
     *     netto: float,
     *     brutto: float,
     *     plastic: float,
     *     cardboard_i: float,
     *     cardboard_ii: float,
     *     wood: float
     * }  $stats
     */
    public static function formatWeightsLine(array $stats, InvoiceLanguage $language = InvoiceLanguage::English): ?string
    {
        if ($stats['items'] <= 0) {
            return null;
        }

        $t = InvoicePdfTranslator::bilingualStrings();

        $packingParts = [];

        if ($stats['plastic'] > 0) {
            $packingParts[] = sprintf('%s kg-%s', self::formatKg($stats['plastic']), $t['plastic']);
        }

        if ($stats['cardboard_i'] > 0) {
            $packingParts[] = sprintf('%s kg-%s', self::formatKg($stats['cardboard_i']), $t['carton_i']);
        }

        if ($stats['cardboard_ii'] > 0) {
            $packingParts[] = sprintf('%s kg-%s', self::formatKg($stats['cardboard_ii']), $t['carton_ii']);
        }

        if ($packingParts === []) {
            return null;
        }

        // Legacy layout: "Packing: 10,5 kg-plastic; 14 kg-cardboard I; 10,5 kg-cardboard II"
        return $t['packing'].': '.implode('; ', $packingParts);
    }

    /**
     * Rolls per pallet: prefer Shipping “Items on euroaluse” when set meaningfully,
     * otherwise the package profile.
     */
    public static function resolveItemsOnPalette(?Package $package): int
    {
        $fromPackage = max(0, (int) ($package !== null ? $package->items_on_palette : 0));
        $fromShipping = 0;

        try {
            $fromShipping = max(0, (int) (ShippingSetting::defaultProvider()->items_on_euroaluse ?? 0));
        } catch (\Throwable) {
            $fromShipping = 0;
        }

        // Default shipping stub uses 1 — ignore that and keep package capacity.
        if ($fromShipping > 1) {
            return $fromShipping;
        }

        return max(1, $fromPackage > 0 ? $fromPackage : 1);
    }

    /**
     * Auto pallet count from item qty + package / shipping capacity (ignores order override).
     */
    public static function autoPalletCount(int $items, ?Package $package): int
    {
        if ($package === null || $items <= 0) {
            return 0;
        }

        $itemsOnPalette = self::resolveItemsOnPalette($package);

        return max(1, (int) ceil($items / $itemsOnPalette));
    }

    /**
     * Minimum pallets required so no pallet exceeds {@see MAX_ROLLS_PER_PALLET}.
     */
    public static function recommendedPalletCount(int $rolls): int
    {
        if ($rolls <= 0) {
            return 0;
        }

        return max(1, (int) ceil($rolls / self::MAX_ROLLS_PER_PALLET));
    }

    /**
     * Warning when chosen pallet count would overload beyond max rolls/pallet.
     *
     * Examples:
     * - 21 rolls / 1 pallet → needs 2nd pallet
     * - 42 rolls / 2 pallets → 2 full + starting 3rd
     */
    public static function palletLoadWarning(int $rolls, int $pallets): ?string
    {
        if ($rolls <= 0 || $pallets <= 0) {
            return null;
        }

        $recommended = self::recommendedPalletCount($rolls);

        if ($pallets >= $recommended) {
            return null;
        }

        $full = intdiv($rolls, self::MAX_ROLLS_PER_PALLET);
        $remainder = $rolls % self::MAX_ROLLS_PER_PALLET;
        $ordinal = self::ordinal($recommended);

        if ($remainder === 0) {
            return sprintf(
                '%d rolls on %d pallet(s) exceeds max %d/pallet. Needs %d pallets.',
                $rolls,
                $pallets,
                self::MAX_ROLLS_PER_PALLET,
                $recommended,
            );
        }

        return sprintf(
            '%d rolls on %d pallet(s) exceeds max %d/pallet. Needs %d pallets (%d full + starting %s).',
            $rolls,
            $pallets,
            self::MAX_ROLLS_PER_PALLET,
            $recommended,
            $full,
            $ordinal,
        );
    }

    /**
     * Email / preview line: roll count + pallet stack (+ overload warning when needed).
     */
    public static function formatPalletStackLines(int $rolls, int $pallets): string
    {
        if ($pallets <= 0) {
            return '';
        }

        $lines = [
            sprintf(
                '%d roll(s) · Stack on %d pallet(s) (max %d/pallet).',
                max(0, $rolls),
                $pallets,
                self::MAX_ROLLS_PER_PALLET,
            ),
        ];

        $warning = self::palletLoadWarning($rolls, $pallets);
        if ($warning !== null) {
            $lines[] = 'WARNING: '.$warning;
        }

        return implode("\n", $lines);
    }

    private static function ordinal(int $number): string
    {
        $mod100 = $number % 100;
        if ($mod100 >= 11 && $mod100 <= 13) {
            return $number.'th';
        }

        return match ($number % 10) {
            1 => $number.'st',
            2 => $number.'nd',
            3 => $number.'rd',
            default => $number.'th',
        };
    }

    /**
     * Resolve pallet count from optional override, else auto from amounts + package.
     *
     * @param  array<string|int, int>  $amounts
     */
    public static function resolvePalletCountFromAmounts(array $amounts, ?int $packageId = null, ?int $override = null): int
    {
        $items = 0;
        foreach ($amounts as $qty) {
            $qty = (int) $qty;
            if ($qty > 0) {
                $items += $qty;
            }
        }

        if ($items <= 0) {
            return 0;
        }

        if ($override !== null && $override > 0) {
            return $override;
        }

        $package = filled($packageId) ? Package::query()->find($packageId) : null;
        if ($package === null) {
            $package = Package::query()->orderBy('id')->first();
        }

        return self::autoPalletCount($items, $package);
    }

    public static function resolvePackage(Order $order): ?Package
    {
        $order->loadMissing(['package', 'orderItems.product.color.collection.supplier']);

        if ($order->package !== null) {
            return $order->package;
        }

        $votes = [];

        foreach ($order->orderItems as $item) {
            $packageId = $item->product?->color?->collection?->supplier?->default_package_id;

            if (! filled($packageId)) {
                continue;
            }

            $votes[(int) $packageId] = ($votes[(int) $packageId] ?? 0) + (int) $item->amount;
        }

        if ($votes !== []) {
            arsort($votes);

            return Package::query()->find((int) array_key_first($votes));
        }

        $id = Package::query()->orderBy('id')->value('id');

        return filled($id) ? Package::query()->find((int) $id) : null;
    }

    /**
     * @return array{
     *     items: int,
     *     packages: int,
     *     palletes: int,
     *     netto: float,
     *     brutto: float,
     *     plastic: float,
     *     cardboard_i: float,
     *     cardboard_ii: float,
     *     wood: float,
     *     weight_source: 'product'|'package'|'none',
     *     missing_weight_rolls: int
     * }
     */
    private static function emptyStats(int $items = 0): array
    {
        return [
            'items' => $items,
            'packages' => 0,
            'palletes' => 0,
            'netto' => 0.0,
            'brutto' => 0.0,
            'plastic' => 0.0,
            'cardboard_i' => 0.0,
            'cardboard_ii' => 0.0,
            'wood' => 0.0,
            'weight_source' => 'none',
            'missing_weight_rolls' => $items,
        ];
    }

    public static function formatKgLabel(float $value): string
    {
        return self::formatKg($value).' kg';
    }

    private static function formatKg(float $value): string
    {
        if (abs($value - round($value)) < 0.0005) {
            return number_format($value, 0, ',', '');
        }

        return rtrim(rtrim(number_format($value, 3, ',', ''), '0'), ',');
    }
}
