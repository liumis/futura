<?php

use App\Services\Darbai6ProductCodeImporter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Apply Darbai_6 „F Duomenys“ Prekės kodas onto products as alternative_code / dsv_code
 * (Futura SKUs, Mayur 25229E… DSV codes, CATALOGUES aliases).
 *
 * Snapshot: database/data/darbai6-product-codes.json
 * Idempotent: skips rows that already match.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('products')) {
            return;
        }

        $path = database_path('data/darbai6-product-codes.json');
        if (! is_file($path)) {
            return;
        }

        app(Darbai6ProductCodeImporter::class)->import($path);
    }

    public function down(): void
    {
        // Keep applied codes — they may have been edited in production.
    }
};
