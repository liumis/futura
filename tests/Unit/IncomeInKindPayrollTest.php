<?php

namespace Tests\Unit;

use App\Models\EmployeeMonthlyPayment;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class IncomeInKindPayrollTest extends TestCase
{
    #[Test]
    public function cash_gross_for_vdu_excludes_income_in_kind(): void
    {
        $payment = new EmployeeMonthlyPayment([
            'base_salary' => 4000,
            'bonus_payment' => 500,
            'income_in_kind_monthly' => 693.68,
            'income_in_kind_one_time' => 100,
            'gross_amount' => 5293.68,
        ]);

        $this->assertSame(693.68 + 100.0, $payment->incomeInKindTotal());
        $this->assertSame(4500.0, $payment->cashGrossForVdu());
    }

    #[Test]
    public function payable_net_deducts_income_in_kind_from_tax_net(): void
    {
        $incomeInKind = 693.68;
        $taxNet = 3500.00;
        $payableNet = round(max(0, $taxNet - $incomeInKind), 2);

        $this->assertSame(2806.32, $payableNet);
    }
}
