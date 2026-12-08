<?php

use App\Models\Product;
use App\Models\StockManualUpdate;
use App\Services\ExternalStockImporter;
use App\Services\ExternalStockTitleParser;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Reconcile product stock/costs from Likučiai PDF 2026-12-08.
 * Snapshot: database/data/stock-likuciai-2026-12-08.json.
 * Idempotent: re-running applies the same quantities/costs.
 * Leather/catalog rows absent from the stock section are zeroed.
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
            $payload['source'] ?? 'stock-likuciai-2026-12-08.json',
        );

        $this->zeroAbsentStock($rows);
    }

    public function down(): void
    {
        // Keep reconciled stock; not safely reversible.
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function zeroAbsentStock(array $rows): void
    {
        $titles = new ExternalStockTitleParser;
        $leatherKeys = [];
        $catalogCodes = [];

        foreach ($rows as $row) {
            if (($row['section'] ?? 'stock') !== 'stock') {
                continue;
            }

            $name = isset($row['name']) ? (string) $row['name'] : null;
            $code = strtoupper(trim((string) ($row['code'] ?? '')));

            if ($titles->isLeather($name)) {
                $parsed = $titles->parseLeather($name);
                if ($parsed === null) {
                    continue;
                }

                $leatherKeys[$this->leatherKey(
                    $parsed['collection'],
                    $parsed['color_code'],
                    $parsed['color_name'],
                    $parsed['size'],
                )] = true;

                continue;
            }

            if ($code !== '') {
                $catalogCodes[$code] = true;
            }
        }

        Product::query()
            ->with(['productType', 'color.collection'])
            ->where('current_amount', '>', 0)
            ->orderBy('id')
            ->each(function (Product $product) use ($leatherKeys, $catalogCodes): void {
                if ($product->isCatalog()) {
                    $code = strtoupper(trim((string) $product->product_code));
                    $alt = strtoupper(trim((string) $product->alternative_code));
                    if (isset($catalogCodes[$code]) || ($alt !== '' && isset($catalogCodes[$alt]))) {
                        return;
                    }

                    $this->zeroProduct($product);

                    return;
                }

                $collection = strtoupper(trim((string) ($product->color?->collection?->name ?? '')));
                $colorCode = trim((string) ($product->color?->color_code ?? ''));
                $colorName = strtoupper(trim((string) ($product->color?->color_name ?? '')));
                $size = preg_replace('/\D+/', '', (string) $product->name) ?: (string) $product->name;

                if ($collection === '' || $colorCode === '' || $colorName === '' || $size === '') {
                    return;
                }

                $key = $this->leatherKey($collection, $colorCode, $colorName, $size);
                if (isset($leatherKeys[$key])) {
                    return;
                }

                $this->zeroProduct($product);
            });
    }

    private function leatherKey(string $collection, string $colorCode, string $colorName, string $size): string
    {
        return implode('|', [
            strtoupper($collection),
            $colorCode,
            strtoupper($colorName),
            $size,
        ]);
    }

    private function zeroProduct(Product $product): void
    {
        $old = (int) $product->current_amount;
        if ($old === 0) {
            return;
        }

        Product::withoutEvents(function () use ($product): void {
            $product->update(['current_amount' => 0]);
        });

        StockManualUpdate::query()->create([
            'product_id' => $product->getKey(),
            'user_id' => null,
            'old_amount' => $old,
            'new_amount' => 0,
            'created_at' => now(),
        ]);
    }
};