<?php

use App\Models\Package;
use App\Models\ShippingSetting;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $itemsOnEuroaluse = (int) (ShippingSetting::query()
            ->where('is_default', true)
            ->value('items_on_euroaluse')
            ?? ShippingSetting::query()->orderBy('id')->value('items_on_euroaluse')
            ?? 0);

        if ($itemsOnEuroaluse <= 0) {
            $itemsOnEuroaluse = 20;
        }

        Package::query()->update([
            'items_on_palette' => $itemsOnEuroaluse,
        ]);
    }

    public function down(): void
    {
        // Irreversible data sync — previous per-package values are not retained.
    }
};
