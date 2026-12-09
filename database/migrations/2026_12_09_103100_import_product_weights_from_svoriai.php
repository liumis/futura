<?php

use App\Services\ProductWeightExcelImporter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasColumn('products', 'weight')) {
            return;
        }

        $path = database_path('data/svoriai-weights.xlsx');
        if (! is_file($path)) {
            return;
        }

        app(ProductWeightExcelImporter::class)->import($path);
    }

    public function down(): void
    {
        // Weights may have been edited after import — do not wipe.
    }
};
