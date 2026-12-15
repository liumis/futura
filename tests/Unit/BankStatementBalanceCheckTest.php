<?php

namespace Tests\Unit;

use App\Enums\BankStatementDirection;
use App\Models\BankStatementImport;
use App\Models\BankStatementTransaction;
use App\Services\BankStatements\BankStatementBalanceCheck;
use Tests\TestCase;

class BankStatementBalanceCheckTest extends TestCase
{
    public function test_closing_matches_opening_plus_signed_lines(): void
    {
        $check = BankStatementBalanceCheck::forImport($this->import(100, 130));

        $this->assertTrue($check['matches']);
        $this->assertSame(30.0, $check['movement']);
        $this->assertNull($check['mismatch']);
    }

    public function test_closing_that_does_not_add_up_is_a_mismatch(): void
    {
        $check = BankStatementBalanceCheck::forImport($this->import(100, 140));

        $this->assertFalse($check['matches']);
        $this->assertSame(130.0, $check['expected_closing']);
        $this->assertNotNull($check['mismatch']);
    }

    public function test_missing_balance_is_not_treated_as_a_mismatch(): void
    {
        $check = BankStatementBalanceCheck::forImport($this->import(null, null));

        $this->assertNull($check['matches']);
        $this->assertNull($check['mismatch']);
    }

    private function import(?float $opening, ?float $closing): BankStatementImport
    {
        $import = new BankStatementImport([
            'opening_balance' => $opening,
            'closing_balance' => $closing,
        ]);
        $import->setRelation('transactions', collect([
            new BankStatementTransaction([
                'direction' => BankStatementDirection::Credit,
                'amount' => 50,
            ]),
            new BankStatementTransaction([
                'direction' => BankStatementDirection::Debit,
                'amount' => 20,
            ]),
        ]));

        return $import;
    }
}
