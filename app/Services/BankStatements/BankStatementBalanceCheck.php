<?php

namespace App\Services\BankStatements;

use App\Enums\BankStatementDirection;
use App\Models\BankStatementImport;
use App\Models\BankStatementTransaction;
use App\Support\Money;

final class BankStatementBalanceCheck
{
    /**
     * @return array{
     *     opening: ?float,
     *     closing: ?float,
     *     movement: float,
     *     expected_closing: ?float,
     *     matches: ?bool,
     *     mismatch: ?string
     * }
     */
    public static function forImport(BankStatementImport $import): array
    {
        $import->loadMissing('transactions');

        $opening = self::amount($import->opening_balance);
        $closing = self::amount($import->closing_balance);
        $movement = 0.0;

        foreach ($import->transactions as $transaction) {
            if (! $transaction instanceof BankStatementTransaction) {
                continue;
            }

            $signed = $transaction->direction === BankStatementDirection::Credit
                ? (float) $transaction->amount
                : -1 * (float) $transaction->amount;
            $movement = round($movement + $signed, 2);
        }

        $expected = $opening !== null ? round($opening + $movement, 2) : null;
        $matches = null;
        $mismatch = null;

        if ($expected !== null && $closing !== null) {
            $matches = abs($closing - $expected) < 0.015;
            if (! $matches) {
                $mismatch = 'Balance mismatch: opening '.Money::format($opening)
                    .' + lines '.Money::format($movement)
                    .' = '.Money::format($expected)
                    .', statement closing is '.Money::format($closing).'.';
            }
        }

        return [
            'opening' => $opening,
            'closing' => $closing,
            'movement' => $movement,
            'expected_closing' => $expected,
            'matches' => $matches,
            'mismatch' => $mismatch,
        ];
    }

    /**
     * @param  list<float|null>  $amounts
     */
    public static function amountsDisagree(array $amounts): bool
    {
        $present = [];
        foreach ($amounts as $amount) {
            if ($amount !== null) {
                $present[] = $amount;
            }
        }

        if (count($present) < 2) {
            return false;
        }

        $first = $present[0];
        foreach ($present as $amount) {
            if (abs($amount - $first) >= 0.015) {
                return true;
            }
        }

        return false;
    }

    private static function amount(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return round((float) $value, 2);
    }
}
