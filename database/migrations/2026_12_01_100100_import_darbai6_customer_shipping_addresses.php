<?php

use App\Services\Darbai6ShippingAddressImporter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Map Darbai_6 „Adresai“ (Futura + Karmman) onto matching customer users as
 * shipping addresses (multi + default). Snapshot: database/data/darbai6-adresai.json
 *
 * Idempotent: skips addresses that already exist for the matched customer
 * (normalized). Safe to re-run after the create_customer_shipping_addresses migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('customer_shipping_addresses')) {
            return;
        }

        $path = database_path('data/darbai6-adresai.json');
        if (! is_file($path)) {
            return;
        }

        app(Darbai6ShippingAddressImporter::class)->import($path);
    }

    public function down(): void
    {
        // Keep imported addresses — they may have been edited in production.
    }
};
