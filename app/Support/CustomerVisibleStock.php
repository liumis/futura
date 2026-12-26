<?php

namespace App\Support;

class CustomerVisibleStock
{
    public const CAP = 5;

    public static function itemsLabel(int $items): string
    {
        $items = max(0, $items);

        return $items > self::CAP ? self::CAP.'+' : (string) $items;
    }

    public static function orderableItems(int $available): int
    {
        return min(max(0, $available), self::CAP);
    }

    public static function isCustomerViewer(): bool
    {
        return auth()->user()?->hasRole('customer') ?? false;
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    public static function maskQuickOrderLine(array $line): array
    {
        if (! ($line['matched'] ?? false)) {
            return $line;
        }

        $amount = (int) ($line['amount'] ?? 0);
        $size = $line['size_meters'] ?? null;
        $stock = $line['stock'] ?? null;
        $stockLabel = $stock === null ? '—' : self::itemsLabel((int) $stock);
        $parts = [];

        if ($size) {
            $meters = $amount * (float) $size;
            $parts[] = sprintf(
                '%d rit × %s m = %s m · stock %s',
                $amount,
                rtrim(rtrim(number_format((float) $size, 2, '.', ''), '0'), '.'),
                rtrim(rtrim(number_format($meters, 2, '.', ''), '0'), '.'),
                $stockLabel,
            );
        } else {
            $parts[] = sprintf('%d rit · stock %s', $amount, $stockLabel);
        }

        if (($line['warning'] ?? '') !== '') {
            $parts[] = (string) $line['warning'];
        }

        $line['detail'] = implode(' · ', $parts);

        return $line;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public static function maskQuickOrderLines(array $lines): array
    {
        return array_values(array_map(
            fn (array $line): array => self::maskQuickOrderLine($line),
            $lines,
        ));
    }
}
