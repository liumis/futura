<?php

namespace Tests\Unit;

use App\Enums\EmployeeStatus;
use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\EmployeeMonthlyPayment;
use App\Models\Invoice;
use App\Models\InvoiceCode;
use App\Models\InvoiceFinanceLine;
use App\Models\User;
use App\Services\DuPayrollJournalExcelImporter;
use App\Services\PayrollLedgerPoster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DuPayrollJournalNovemberImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_november_journal_matches_the_booked_payroll_entry(): void
    {
        $this->actingAs(User::factory()->create());
        CompanySetting::instance()->update([
            'company_name' => 'Futura Textiles Europe, UAB',
            'company_id' => '306740042',
            'company_address' => 'Šiauliai',
        ]);
        foreach (['6304', '63041', '63042', '4480', '4481', '4482'] as $code) {
            InvoiceCode::query()->firstOrCreate(['code' => $code], ['name' => $code]);
        }
        foreach ([['Deividas', 'Arman'], ['Žaneta', 'Jocienė'], ['Kristina', 'Arman']] as [$name, $surname]) {
            Employee::query()->create(['name' => $name, 'surname' => $surname, 'status' => EmployeeStatus::Active]);
        }

        $result = DuPayrollJournalExcelImporter::import(database_path('data/du/DU 2026 11 Futura Textiles Europe UAB.xlsx'));

        $this->assertSame([2026, 11, 3], [$result['year'], $result['month'], $result['created']]);
        $this->assertSame([], $result['unmatched']);

        $byName = [];
        foreach ($result['payments'] as $payment) {
            if (! $payment instanceof EmployeeMonthlyPayment) {
                continue;
            }
            $employee = $payment->employee;
            if (! $employee instanceof Employee) {
                continue;
            }
            $byName[$employee->fullName()] = $payment;
        }

        $deividas = $byName['Deividas Arman'];
        $this->assertSame('2026-11-30', Carbon::parse($deividas->payment_date)->toDateString());
        $this->assertEqualsWithDelta(3942.73, (float) $deividas->gross_amount, 0.001);
        $this->assertEqualsWithDelta(2385.35, (float) $deividas->net_amount, 0.001);
        $this->assertEqualsWithDelta(788.55, (float) $deividas->gpm_amount, 0.001);
        $this->assertEqualsWithDelta(768.83, (float) $deividas->sodra_employee_amount, 0.001);
        $this->assertEqualsWithDelta(98.17, (float) $deividas->sodra_employer_amount, 0.001);
        $this->assertNull($deividas->bonus_payment);

        $zaneta = $byName['Žaneta Jocienė'];
        $this->assertEqualsWithDelta(4959.00, (float) $zaneta->gross_amount, 0.001);
        $this->assertEqualsWithDelta(3000.19, (float) $zaneta->net_amount, 0.001);
        $this->assertEqualsWithDelta(87.77, (float) $zaneta->sodra_employer_amount, 0.001);
        $this->assertNull($zaneta->bonus_payment);

        $kristina = $byName['Kristina Arman'];
        $this->assertEqualsWithDelta(490.15, (float) $kristina->gross_amount, 0.001);
        $this->assertEqualsWithDelta(296.54, (float) $kristina->net_amount, 0.001);
        $this->assertEqualsWithDelta(8.68, (float) $kristina->sodra_employer_amount, 0.001);

        $this->assertEqualsWithDelta(9391.88, (float) $result['payments']->sum('gross_amount'), 0.001);
        $this->assertEqualsWithDelta(5682.08, (float) $result['payments']->sum('net_amount'), 0.001);
        $this->assertEqualsWithDelta(1878.38, (float) $result['payments']->sum('gpm_amount'), 0.001);

        $posted = PayrollLedgerPoster::postMonth(2026, 11);
        $this->assertNotNull($posted);
        $invoice = Invoice::query()->with('financeLines.invoiceCode')->findOrFail($posted['invoice_id']);
        $lines = [];
        foreach ($invoice->financeLines as $line) {
            if (! $line instanceof InvoiceFinanceLine) {
                continue;
            }
            $code = $line->invoiceCode;
            if (! $code instanceof InvoiceCode) {
                continue;
            }
            $lines[$code->code] = $line;
        }

        $wage = $lines[PayrollLedgerPoster::WAGE_EXPENSE] ?? null;
        $employerOrdinary = $lines[PayrollLedgerPoster::EMPLOYER_SODRA_177] ?? null;
        $employerDirector = $lines[PayrollLedgerPoster::EMPLOYER_SODRA_249] ?? null;
        $net = $lines[PayrollLedgerPoster::NET_PAYABLE] ?? null;
        $gpm = $lines[PayrollLedgerPoster::GPM_PAYABLE] ?? null;
        $sodra = $lines[PayrollLedgerPoster::SODRA_PAYABLE] ?? null;
        $this->assertInstanceOf(InvoiceFinanceLine::class, $wage);
        $this->assertInstanceOf(InvoiceFinanceLine::class, $employerOrdinary);
        $this->assertInstanceOf(InvoiceFinanceLine::class, $employerDirector);
        $this->assertInstanceOf(InvoiceFinanceLine::class, $net);
        $this->assertInstanceOf(InvoiceFinanceLine::class, $gpm);
        $this->assertInstanceOf(InvoiceFinanceLine::class, $sodra);
        $this->assertEqualsWithDelta(9391.88, (float) $wage->debit, 0.001);
        $this->assertEqualsWithDelta(96.45, (float) $employerOrdinary->debit, 0.001);
        $this->assertEqualsWithDelta(98.17, (float) $employerDirector->debit, 0.001);
        $this->assertEqualsWithDelta(5682.08, (float) $net->credit, 0.001);
        $this->assertEqualsWithDelta(1878.38, (float) $gpm->credit, 0.001);
        $this->assertEqualsWithDelta(2026.04, (float) $sodra->credit, 0.001);
        $debit = 0.0;
        $credit = 0.0;
        foreach ($lines as $line) {
            $debit += (float) $line->debit;
            $credit += (float) $line->credit;
        }
        $this->assertEqualsWithDelta($debit, $credit, 0.001);
    }
}
