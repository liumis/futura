<?php

namespace Tests\Unit;

use App\Enums\EmployeeStatus;
use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\InvoiceCode;
use App\Models\User;
use App\Services\DuPayrollJournalExcelImporter;
use App\Services\PayrollLedgerPoster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DuPayrollJournalOctoberImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_october_journal_without_treating_vacation_pay_as_bonus(): void
    {
        $this->actingAs(User::factory()->create());
        CompanySetting::instance()->update([
            'company_name' => 'Futura Textiles Europe, UAB',
            'company_id' => '306740042',
            'company_address' => 'Šiauliai',
        ]);
        foreach (['6304', '4480', '4481', '4482', '6305'] as $code) {
            InvoiceCode::query()->firstOrCreate(['code' => $code], ['name' => $code]);
        }
        foreach ([['Deividas', 'Arman'], ['Žaneta', 'Jocienė'], ['Kristina', 'Arman']] as [$name, $surname]) {
            Employee::query()->create(['name' => $name, 'surname' => $surname, 'status' => EmployeeStatus::Active]);
        }

        $result = DuPayrollJournalExcelImporter::import(database_path('data/du/DU 2026 10 Futura Textiles Europe UAB.xlsx'));

        $this->assertSame([2026, 10, 3], [$result['year'], $result['month'], $result['created']]);
        $this->assertSame([], $result['unmatched']);

        $byName = $result['payments']->keyBy(fn ($p) => $p->employee->fullName());
        $deividas = $byName['Deividas Arman'];
        $this->assertSame('2026-10-31', $deividas->payment_date->toDateString());
        $this->assertEqualsWithDelta(3997.40, (float) $deividas->gross_amount, 0.001);
        $this->assertEqualsWithDelta(2418.43, (float) $deividas->net_amount, 0.001);
        $this->assertEqualsWithDelta(799.48, (float) $deividas->gpm_amount, 0.001);
        $this->assertEqualsWithDelta(779.49, (float) $deividas->sodra_employee_amount, 0.001);
        $this->assertEqualsWithDelta(99.54, (float) $deividas->sodra_employer_amount, 0.001);
        $this->assertNull($deividas->bonus_payment);

        $zaneta = $byName['Žaneta Jocienė'];
        $this->assertEqualsWithDelta(4964.72, (float) $zaneta->gross_amount, 0.001);
        $this->assertNull($zaneta->bonus_payment);

        $this->assertEqualsWithDelta(5640.33, (float) $result['payments']->sum('net_amount'), 0.001);

        $posted = PayrollLedgerPoster::postMonth(2026, 10);
        $this->assertNotNull($posted);
        $lines = Invoice::query()->findOrFail($posted['invoice_id'])->financeLines;
        $this->assertEqualsWithDelta((float) $lines->sum('debit'), (float) $lines->sum('credit'), 0.001);
    }
}
