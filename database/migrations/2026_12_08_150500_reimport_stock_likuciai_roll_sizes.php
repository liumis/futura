<?php

use App\Services\ExternalStockImporter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Re-apply 2026-12-08 Likučiai snapshot after roll-size allocation fix
 * (25m / 50m rows land on 25m SKUs instead of rounding onto 30m).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (app()->environment('testing') || ! Schema::hasTable('products')) {
            return;
        }

        $path = database_path('data/stock-likuciai-2026-12-08.json');
        if (! is_file($path)) {
            return;
        }

        /** @var array{rows?: list<array<string, mixed>>, source?: string} $payload */
        $payload = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $rows = $payload['rows'] ?? [];
        if ($rows === []) {
            return;
        }

        app(ExternalStockImporter::class)->importFromRows(
            $rows,
            ($payload['source'] ?? 'stock-likuciai-2026-12-08.json').' (roll sizes)',
        );
    }

    public function down(): void
    {
        // Keep reconciled stock; not safely reversible.
    }
};