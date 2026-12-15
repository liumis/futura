<?php

namespace App\Services;

use App\Models\InvoiceCode;
use Illuminate\Support\Facades\DB;

class InvoiceCodeImporter
{
    /**
     * @return array{created: int, updated: int, total: int}
     */
    public static function importFromFile(string $path): array
    {
        if (! is_file($path)) {
            throw new \InvalidArgumentException('Invoice codes file not found: '.$path);
        }

        return self::importFromText(file_get_contents($path) ?: '');
    }

    /**
     * Company accounts that are not in the standard chart. The parent code is
     * explicit because it is not always the longest prefix (63041 belongs to 63,
     * not 6304).
     *
     * @return array{created: int, updated: int, total: int}
     */
    public static function importCompanyFile(string $path): array
    {
        if (! is_file($path)) {
            throw new \InvalidArgumentException('Invoice codes file not found: '.$path);
        }

        return self::importAssigned(self::parseAssigned(file_get_contents($path) ?: ''));
    }

    /**
     * @return list<array{code: string, name: string, parent: string|null}>
     */
    public static function parseAssigned(string $text): array
    {
        $entries = [];

        foreach (preg_split('/\R/u', $text) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $parts = array_map(fn (string $part): string => trim($part), explode("\t", $line));
            $code = $parts[0] ?? '';
            $name = preg_replace('/\s+/u', ' ', $parts[1] ?? '') ?? '';
            $parent = $parts[2] ?? '';
            if ($code === '' || $name === '' || preg_match('/^[0-9A-Za-z]+$/', $code) !== 1) {
                continue;
            }

            $entries[] = [
                'code' => $code,
                'name' => $name,
                'parent' => $parent !== '' ? $parent : null,
            ];
        }

        return $entries;
    }

    /**
     * @param  list<array{code: string, name: string, parent: string|null}>  $entries
     * @return array{created: int, updated: int, total: int}
     */
    public static function importAssigned(array $entries): array
    {
        $created = 0;
        $updated = 0;

        usort($entries, function (array $left, array $right): int {
            $lengthCompare = strlen($left['code']) <=> strlen($right['code']);

            return $lengthCompare !== 0 ? $lengthCompare : strcmp($left['code'], $right['code']);
        });

        DB::transaction(function () use ($entries, &$created, &$updated): void {
            /** @var array<string, int> $codeToId */
            $codeToId = InvoiceCode::query()
                ->pluck('id', 'code')
                ->all();

            foreach ($entries as $entry) {
                $parentCode = $entry['parent'];
                $parentId = $parentCode !== null ? ($codeToId[$parentCode] ?? null) : null;
                $existingId = $codeToId[$entry['code']] ?? null;
                $attributes = ['name' => $entry['name']];
                if ($parentCode === null || $parentId !== null) {
                    $attributes['parent_id'] = $parentId;
                }

                if ($existingId === null) {
                    $record = InvoiceCode::query()->create([
                        'code' => $entry['code'],
                        'name' => $entry['name'],
                        'parent_id' => $parentId,
                    ]);
                    $codeToId[$entry['code']] = (int) $record->getKey();
                    $created++;

                    continue;
                }

                InvoiceCode::query()->whereKey($existingId)->update($attributes);
                $updated++;
            }
        });

        return [
            'created' => $created,
            'updated' => $updated,
            'total' => count($entries),
        ];
    }

    /**
     * @return array{created: int, updated: int, total: int}
     */
    public static function importFromText(string $text): array
    {
        $entries = self::parseEntries($text);

        return self::persistEntries($entries);
    }

    /**
     * @return list<array{code: string, name: string}>
     */
    public static function parseEntries(string $text): array
    {
        $entries = [];
        $current = null;

        foreach (preg_split('/\R/u', $text) as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            if (preg_match('/^(\d+)\s+(.+)$/u', $line, $matches)) {
                if ($current !== null) {
                    $entries[] = $current;
                }

                $current = [
                    'code' => $matches[1],
                    'name' => trim($matches[2]),
                ];

                continue;
            }

            if ($current !== null) {
                $current['name'] = trim($current['name'].' '.$line);
            }
        }

        if ($current !== null) {
            $entries[] = $current;
        }

        return $entries;
    }

    /**
     * @param  list<array{code: string, name: string}>  $entries
     * @return array{created: int, updated: int, total: int}
     */
    public static function persistEntries(array $entries): array
    {
        $created = 0;
        $updated = 0;

        usort($entries, function (array $left, array $right): int {
            $lengthCompare = strlen($left['code']) <=> strlen($right['code']);

            return $lengthCompare !== 0 ? $lengthCompare : strcmp($left['code'], $right['code']);
        });

        DB::transaction(function () use ($entries, &$created, &$updated): void {
            /** @var array<string, int> $codeToId */
            $codeToId = InvoiceCode::query()
                ->pluck('id', 'code')
                ->all();

            foreach ($entries as $entry) {
                $parentId = self::resolveParentId($entry['code'], $codeToId);

                $existingId = $codeToId[$entry['code']] ?? null;

                if ($existingId === null) {
                    $record = InvoiceCode::query()->create([
                        'code' => $entry['code'],
                        'name' => $entry['name'],
                        'parent_id' => $parentId,
                    ]);

                    $codeToId[$entry['code']] = $record->id;
                    $created++;

                    continue;
                }

                InvoiceCode::query()
                    ->whereKey($existingId)
                    ->update([
                        'name' => $entry['name'],
                        'parent_id' => $parentId,
                    ]);

                $updated++;
            }
        });

        return [
            'created' => $created,
            'updated' => $updated,
            'total' => count($entries),
        ];
    }

    /**
     * @param  array<string, int>  $codeToId
     */
    public static function resolveParentId(string $code, array $codeToId): ?int
    {
        $bestParentId = null;
        $bestLength = 0;

        foreach ($codeToId as $parentCode => $parentId) {
            if ($parentCode === $code) {
                continue;
            }

            if (str_starts_with($code, $parentCode) && strlen($parentCode) > $bestLength) {
                $bestLength = strlen($parentCode);
                $bestParentId = $parentId;
            }
        }

        return $bestParentId;
    }
}
