<?php

namespace App\Services;

use App\Models\Package;
use App\Models\ShippingSetting;
use Illuminate\Support\Facades\Schema;

class DefaultPalletRollCapacity
{
    public const ROLLS_PER_PALLET = OrderPackageCalculator::MAX_ROLLS_PER_PALLET;

    /**
     * @return array{packages: int, shipping: int}
     */
    public function apply(): array
    {
        $packages = 0;
        $shipping = 0;

        if (Schema::hasTable('packages') && Schema::hasColumn('packages', 'items_on_palette')) {
            $packages = Package::query()
                ->where('items_on_palette', '!=', self::ROLLS_PER_PALLET)
                ->update(['items_on_palette' => self::ROLLS_PER_PALLET]);
        }

        if (Schema::hasTable('shipping_settings') && Schema::hasColumn('shipping_settings', 'items_on_euroaluse')) {
            $shipping = ShippingSetting::query()
                ->where('items_on_euroaluse', '!=', self::ROLLS_PER_PALLET)
                ->update(['items_on_euroaluse' => self::ROLLS_PER_PALLET]);
        }

        return compact('packages', 'shipping');
    }
}
