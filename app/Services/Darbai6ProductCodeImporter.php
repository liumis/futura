<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

class Darbai6ProductCodeImporter
{
    /**
     * Apply product code snapshot from Darbai_6 F Duomenys (alternative_code / dsv_code).
     *
     * @return array{updated: int, skipped: int, missing: list<string>}
     */
    public function import(string $path): array
    {
        $rows = $this->loadRows($path);

        return $this->importRows($rows);
    }

    /**
     * @param  list<array{product_code: string, alternative_code: ?string, dsv_code: ?string}>  $rows
     * @return array{updated: int, skipped: int, missing: list<string>}
     */
    public function importRows(array $rows): array
    {
        $updated = 0;
        $skipped = 0;
        $missing = [];

        DB::transaction(function () use ($rows, &$updated, &$skipped, &$missing): void {
            foreach ($rows as $row) {
                $productCode = trim((string) ($row['product_code'] ?? ''));
                if ($productCode === '') {
                    continue;
                }

                $product = Product::query()->where('product_code', $productCode)->first();
                if ($product === null) {
                    $missing[] = $productCode;

                    continue;
                }

                $alt = filled($row['alternative_code'] ?? null) ? trim((string) $row['alternative_code']) : null;
                $dsv = filled($row['dsv_code'] ?? null) ? trim((string) $row['dsv_code']) : null;

                $dirty = false;

                if ($alt !== null && strcasecmp((string) ($product->alternative_code ?? ''), $alt) !== 0) {
                    $currentAlt = trim((string) ($product->alternative_code ?? ''));
                    // Preserve supplier SKU if it was stored as alternative_code.
                    if ($currentAlt !== ''
                        && $dsv === null
                        && blank($product->dsv_code)
                        && ! $this->looksLikeFuturaCode($currentAlt)
                        && $this->looksLikeFuturaCode($alt)) {
                        $product->dsv_code = $currentAlt;
                    }
                    $product->alternative_code = $alt;
                    $dirty = true;
                }

                if ($dsv !== null && strcasecmp((string) ($product->dsv_code ?? ''), $dsv) !== 0) {
                    $product->dsv_code = $dsv;
                    $dirty = true;
                }

                if (! $dirty) {
                    $skipped++;

                    continue;
                }

                $product->save();
                $updated++;
            }
        });

        return [
            'updated' => $updated,
            'skipped' => $skipped,
            'missing' => $missing,
        ];
    }

    /**
     * @return list<array{product_code: string, alternative_code: ?string, dsv_code: ?string}>
     */
    public function loadRows(string $jsonPath): array
    {
        if (! is_file($jsonPath)) {
            throw new \RuntimeException('Cannot read: '.$jsonPath);
        }

        /** @var mixed $decoded */
        $decoded = json_decode((string) file_get_contents($jsonPath), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new \RuntimeException('Invalid Darbai_6 product-codes JSON.');
        }

        $rows = array_is_list($decoded) ? $decoded : ($decoded['products'] ?? null);
        if (! is_array($rows)) {
            throw new \RuntimeException('Darbai_6 product-codes JSON must contain a products list.');
        }

        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $productCode = trim((string) ($row['product_code'] ?? ''));
            if ($productCode === '') {
                continue;
            }

            $out[] = [
                'product_code' => $productCode,
                'alternative_code' => filled($row['alternative_code'] ?? null) ? trim((string) $row['alternative_code']) : null,
                'dsv_code' => filled($row['dsv_code'] ?? null) ? trim((string) $row['dsv_code']) : null,
            ];
        }

        return $out;
    }

    protected function looksLikeFuturaCode(string $code): bool
    {
        $upper = strtoupper(trim($code));

        return (bool) preg_match('/^(AGNONA|ARGANO|BORGA|PALOMA|SARAMO|CATANIA)/', $upper)
            || str_contains($upper, 'CATALOG')
            || str_contains($upper, 'KATALOG');
    }
}
