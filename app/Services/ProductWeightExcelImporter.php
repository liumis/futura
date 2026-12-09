<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

class ProductWeightExcelImporter
{
    public function __construct(
        private readonly ExternalStockExcelParser $parser = new ExternalStockExcelParser,
    ) {}

    /**
     * @return array{
     *     updated: int,
     *     unchanged: int,
     *     missing: list<string>,
     *     rows: int
     * }
     */
    public function import(string $path): array
    {
        if (! is_file($path)) {
            throw new RuntimeException('Cannot read weights file: '.$path);
        }

        $spreadsheet = IOFactory::load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $rows = $this->parseRows($sheet);

        return $this->importRows($rows);
    }

    /**
     * @param  list<array{
     *     code: string,
     *     weight: ?float,
     *     tube_weight: ?float,
     *     box_weight: ?float,
     *     bag_weight: ?float
     * }>  $rows
     * @return array{
     *     updated: int,
     *     unchanged: int,
     *     missing: list<string>,
     *     rows: int
     * }
     */
    public function importRows(array $rows): array
    {
        $index = $this->buildCodeIndex();
        $updated = 0;
        $unchanged = 0;
        $missing = [];

        DB::transaction(function () use ($rows, $index, &$updated, &$unchanged, &$missing): void {
            foreach ($rows as $row) {
                $code = $this->parser->normalizeCode($row['code']);
                if ($code === '') {
                    continue;
                }

                $product = $index[$code] ?? null;
                if ($product === null) {
                    $missing[] = $row['code'];

                    continue;
                }

                $payload = [
                    'weight' => $row['weight'],
                    'tube_weight' => $row['tube_weight'],
                    'box_weight' => $row['box_weight'],
                    'bag_weight' => $row['bag_weight'],
                ];

                $dirty = false;
                foreach ($payload as $field => $value) {
                    $current = $product->{$field};
                    $currentRounded = $current === null ? null : round((float) $current, 4);
                    $nextRounded = $value === null ? null : round($value, 4);

                    if ($currentRounded !== $nextRounded) {
                        $product->{$field} = $nextRounded;
                        $dirty = true;
                    }
                }

                if (! $dirty) {
                    $unchanged++;

                    continue;
                }

                $product->save();
                $updated++;
            }
        });

        return [
            'updated' => $updated,
            'unchanged' => $unchanged,
            'missing' => array_values(array_unique($missing)),
            'rows' => count($rows),
        ];
    }

    /**
     * @return list<array{
     *     code: string,
     *     weight: ?float,
     *     tube_weight: ?float,
     *     box_weight: ?float,
     *     bag_weight: ?float
     * }>
     */
    private function parseRows(Worksheet $sheet): array
    {
        $highestRow = (int) $sheet->getHighestDataRow();
        $highestCol = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        $header = $this->findHeader($sheet, $highestRow, $highestCol);
        if ($header === null) {
            throw new RuntimeException('Weights Excel must include KODAS and SVORIS columns.');
        }

        $rows = [];
        for ($row = $header['row'] + 1; $row <= $highestRow; $row++) {
            $code = trim($this->cellString($sheet, $header['code'], $row));
            if ($code === '') {
                continue;
            }

            $rows[] = [
                'code' => $code,
                'weight' => $this->cellFloat($sheet, $header['weight'], $row),
                'tube_weight' => $header['tube'] !== null ? $this->cellFloat($sheet, $header['tube'], $row) : null,
                'box_weight' => $header['box'] !== null ? $this->cellFloat($sheet, $header['box'], $row) : null,
                'bag_weight' => $header['bag'] !== null ? $this->cellFloat($sheet, $header['bag'], $row) : null,
            ];
        }

        return $rows;
    }

    /**
     * @return array{row: int, code: int, weight: int, tube: ?int, box: ?int, bag: ?int}|null
     */
    private function findHeader(Worksheet $sheet, int $highestRow, int $highestColumnIndex): ?array
    {
        $scanTo = min($highestRow, 20);

        for ($row = 1; $row <= $scanTo; $row++) {
            $codeCol = null;
            $weightCol = null;
            $tubeCol = null;
            $boxCol = null;
            $bagCol = null;

            for ($col = 1; $col <= $highestColumnIndex; $col++) {
                $value = $this->normalizeHeader($this->cellString($sheet, $col, $row));
                if ($value === '') {
                    continue;
                }

                if (in_array($value, ['kodas', 'code', 'prekeskodas', 'sku'], true)) {
                    $codeCol = $col;
                } elseif (in_array($value, ['svoris', 'weight', 'svoriskg', 'kg'], true)) {
                    $weightCol = $col;
                } elseif (in_array($value, ['tuta', 'tube', 'core'], true)) {
                    $tubeCol = $col;
                } elseif (in_array($value, ['deze', 'box', 'carton'], true)) {
                    $boxCol = $col;
                } elseif (in_array($value, ['maisas', 'bag', 'sack'], true)) {
                    $bagCol = $col;
                }
            }

            if ($codeCol !== null && $weightCol !== null) {
                return [
                    'row' => $row,
                    'code' => $codeCol,
                    'weight' => $weightCol,
                    'tube' => $tubeCol,
                    'box' => $boxCol,
                    'bag' => $bagCol,
                ];
            }
        }

        return null;
    }

    /**
     * @return array<string, Product>
     */
    private function buildCodeIndex(): array
    {
        $index = [];

        Product::query()
            ->select(['id', 'product_code', 'alternative_code', 'dsv_code', 'weight', 'tube_weight', 'box_weight', 'bag_weight'])
            ->orderBy('id')
            ->chunkById(500, function ($products) use (&$index): void {
                foreach ($products as $product) {
                    foreach ([$product->product_code, $product->alternative_code, $product->dsv_code] as $code) {
                        $normalized = $this->parser->normalizeCode((string) $code);
                        if ($normalized !== '' && ! isset($index[$normalized])) {
                            $index[$normalized] = $product;
                        }
                    }
                }
            });

        return $index;
    }

    private function normalizeHeader(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace(['ū', 'ų', 'ė', 'ę', 'š', 'č', 'ž', 'ą', 'į'], ['u', 'u', 'e', 'e', 's', 'c', 'z', 'a', 'i'], $value);

        return preg_replace('/[^a-z0-9]/', '', $value) ?? '';
    }

    private function cellString(Worksheet $sheet, int $col, int $row): string
    {
        $value = $sheet->getCell(Coordinate::stringFromColumnIndex($col).$row)->getCalculatedValue();

        if (is_bool($value) || $value === null) {
            return '';
        }

        return trim((string) $value);
    }

    private function cellFloat(Worksheet $sheet, int $col, int $row): ?float
    {
        $raw = $this->cellString($sheet, $col, $row);
        if ($raw === '') {
            return null;
        }

        $normalized = str_replace([' ', ','], ['', '.'], $raw);
        if (! is_numeric($normalized)) {
            return null;
        }

        return round((float) $normalized, 4);
    }
}
