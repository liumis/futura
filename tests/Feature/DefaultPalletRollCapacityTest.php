<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\ShippingSetting;
use App\Services\DefaultPalletRollCapacity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DefaultPalletRollCapacityTest extends TestCase
{
    use RefreshDatabase;

    public function test_package_and_shipping_capacities_are_set_to_twenty_rolls(): void
    {
        $package = Package::query()->create([
            'name' => 'Standard',
            'items_on_palette' => 16,
            'total_weight' => 1,
            'plastic_weight' => 0.3,
            'cardboard_i_weight' => 0.4,
            'cardboard_ii_weight' => 0.3,
            'palette_weight' => 14,
        ]);

        $shipping = ShippingSetting::query()->create([
            'name' => 'Raben',
            'is_default' => true,
            'items_on_euroaluse' => 16,
            'euroaluse_price' => 30,
            'default_buffer' => 50,
        ]);

        $updated = app(DefaultPalletRollCapacity::class)->apply();

        $this->assertSame(1, $updated['packages']);
        $this->assertSame(1, $updated['shipping']);
        $this->assertSame(20, (int) $package->fresh()?->items_on_palette);
        $this->assertSame(20, (int) $shipping->fresh()?->items_on_euroaluse);

        $again = app(DefaultPalletRollCapacity::class)->apply();
        $this->assertSame(0, $again['packages']);
        $this->assertSame(0, $again['shipping']);
    }
}
