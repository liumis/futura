<?php

namespace App\Services\BankStatements;

use Illuminate\Support\Facades\Cache;

final class PendingBankStatementImports
{
    /**
     * @return list<array{filename: string, started_at: string}>
     */
    public static function all(?int $userId): array
    {
        if ($userId === null || $userId <= 0) {
            return [];
        }

        $items = Cache::get(self::cacheKey($userId), []);

        return is_array($items) ? array_values($items) : [];
    }

    public static function add(?int $userId, string $filename): void
    {
        if ($userId === null || $userId <= 0 || $filename === '') {
            return;
        }

        $items = self::all($userId);
        $items[] = [
            'filename' => $filename,
            'started_at' => now()->toIso8601String(),
        ];

        Cache::put(self::cacheKey($userId), $items, now()->addHours(2));
    }

    public static function remove(?int $userId, string $filename): void
    {
        if ($userId === null || $userId <= 0) {
            return;
        }

        $items = array_values(array_filter(
            self::all($userId),
            fn (array $item): bool => ($item['filename'] ?? '') !== $filename,
        ));

        if ($items === []) {
            Cache::forget(self::cacheKey($userId));

            return;
        }

        Cache::put(self::cacheKey($userId), $items, now()->addHours(2));
    }

    private static function cacheKey(int $userId): string
    {
        return 'bank-statements:pending-imports:'.$userId;
    }
}
