<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\DB;

class OldSystemProductCodeRepair
{
    /**
     * Restore old-system product codes onto alternative_code / dsv_code.
     *
     * @return array{imported: int, repaired: int}
     */
    public function repair(?string $snapshotPath = null): array
    {
        $snapshotPath ??= database_path('data/darbai6-product-codes.json');
        $imported = 0;

        if (is_file($snapshotPath)) {
            $imported = app(Darbai6ProductCodeImporter::class)->import($snapshotPath)['updated'];
        }

        $repaired = 0;

        DB::transaction(function () use (&$repaired): void {
            $products = Product::query()->with('color')->orderBy('id')->get();

            foreach ($products as $product) {
                if ($this->repairProduct($product, $products)) {
                    $repaired++;
                }
            }
        });

        return [
            'imported' => $imported,
            'repaired' => $repaired,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     */
    private function repairProduct(Product $product, $products): bool
    {
        $size = trim((string) $product->name);
        $alternative = trim((string) ($product->alternative_code ?? ''));
        $dirty = false;

        if ($alternative !== '' && preg_match('/^\d/', $alternative) === 1) {
            if (blank($product->dsv_code)) {
                $product->dsv_code = $alternative;
            }
            $alternative = '';
            $dirty = true;
        }

        if ($alternative === '' || ! $this->looksLikeOldSystemCode($alternative)) {
            $siblingCode = $this->siblingOldCode($product, $products);
            if ($siblingCode !== null) {
                $alternative = $siblingCode;
                $dirty = true;
            }
        }

        if ($alternative !== '' && $this->looksLikeOldSystemCode($alternative) && is_numeric($size)) {
            $product->alternative_code = $alternative;
            $corrected = $product->oldSystemCode();
            if ($corrected !== $alternative && $this->looksLikeOldSystemCode($corrected)) {
                $alternative = $corrected;
                $dirty = true;
            }
        }

        if (! $dirty) {
            return false;
        }

        $product->alternative_code = $alternative !== '' ? $alternative : null;
        $product->save();

        return true;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Product>  $products
     */
    private function siblingOldCode(Product $product, $products): ?string
    {
        $size = trim((string) $product->name);
        if (! is_numeric($size) || blank($product->color_id)) {
            return null;
        }

        foreach ($products as $sibling) {
            if ((int) $sibling->id === (int) $product->id || (int) $sibling->color_id !== (int) $product->color_id) {
                continue;
            }

            $code = trim((string) ($sibling->alternative_code ?? ''));
            if (! $this->looksLikeOldSystemCode($code) || preg_match('/^(.*?)(\d{2})$/', $code, $matches) !== 1) {
                continue;
            }

            return $matches[1].$size;
        }

        return null;
    }

    private function looksLikeOldSystemCode(string $code): bool
    {
        return $code !== '' && preg_match('/[A-Za-z]/', $code) === 1 && preg_match('/^\d/', $code) !== 1;
    }
}
