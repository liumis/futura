<?php

use App\Services\OldSystemProductCodeRepair;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Restore old-system product codes (F Duomenys / Darbai_6) onto alternative_code.
 * Short internal product_code values stay in place for stock imports.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('products')) {
            return;
        }

        app(OldSystemProductCodeRepair::class)->repair();
    }

    public function down(): void
    {
        // Keep repaired old-system codes.
    }
};
