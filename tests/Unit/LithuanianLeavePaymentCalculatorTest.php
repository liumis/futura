<?php

namespace Tests\Unit;

use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\EmployeeMonthlyPayment;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Services\LithuanianLeavePaymentCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LithuanianLeavePaymentCalculatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_vdu_excludes_leave_sick_and_mamadienis_pay_and_days(): void
    {
        $employee = Employee::query()->create([
            'name' => 'Ona',
            'surname' => 'Onaitė',
        ]);

        $annual = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);
        $sick = LeaveRequestType::query()->create([
            'name' => 'Nedarbingumas',
            'timesheet_code' => 'L',
        ]);
        $mama = LeaveRequestType::query()->create([
            'name' => 'Tėvadienis / Mamadienis',
            'timesheet_code' => 'M',
        ]);

        // Sep–Nov payroll (leave starts Dec → VDU base Sep–Nov).
        foreach ([
            '2026-09-30' => 5000.00,
            '2026-10-31' => 5000.00,
            '2026-11-30' => 4882.72,
        ] as $date => $gross) {
            EmployeeMonthlyPayment::query()->create([
                'employee_id' => $employee->getKey(),
                'payment_date' => $date,
                'gross_amount' => $gross,
                'base_salary' => $gross,
            ]);
        }

        // Confirmed leave inside the VDU period — amounts must be excluded.
        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $annual->getKey(),
            'date_from' => '2026-10-06',
            'date_to' => '2026-10-07', // 2 weekdays
            'status' => LeaveRequestStatus::Confirmed,
            'payment_gross' => 400.00,
            'confirmed_at' => now(),
        ]);
        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $sick->getKey(),
            'date_from' => '2026-09-15',
            'date_to' => '2026-09-16', // 2 weekdays
            'status' => LeaveRequestStatus::Confirmed,
            'payment_gross' => 200.00,
            'confirmed_at' => now(),
        ]);
        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $mama->getKey(),
            'date_from' => '2026-11-10',
            'date_to' => '2026-11-10', // 1 weekday
            'status' => LeaveRequestStatus::Confirmed,
            'payment_gross' => 100.00,
            'confirmed_at' => now(),
        ]);

        $result = LithuanianLeavePaymentCalculator::calculate(
            $employee,
            '2026-12-01',
            '2026-12-02',
            $annual,
        );

        $this->assertTrue($result['ok']);
        $this->assertSame('2026-09-01', $result['period_from']);
        $this->assertSame('2026-11-30', $result['period_to']);
        $this->assertEqualsWithDelta(14882.72, $result['period_earnings_raw'], 0.01);
        $this->assertEqualsWithDelta(700.00, $result['period_excluded_pay'], 0.01);
        $this->assertEqualsWithDelta(14182.72, $result['period_earnings'], 0.01);
        $this->assertEqualsWithDelta(5.0, $result['period_excluded_days'], 0.01);
        $this->assertGreaterThan(0, $result['period_worked_days']);
        $this->assertEqualsWithDelta(
            $result['period_earnings'] / $result['period_worked_days'],
            $result['daily_vdu'],
            0.05,
        );
        $this->assertCount(3, $result['exclusions']);
        $this->assertSame(2, $result['leave_working_days']);
        $this->assertStringContainsString('excluding', $result['message']);
    }

    public function test_vdu_calculation_pdf_view_renders_breakdown(): void
    {
        $html = view('pdf.leave-payment-vdu-calculation', [
            'leaveRequestId' => 1,
            'companyName' => 'Test Co',
            'companyId' => '123',
            'employeeName' => 'Ona Onaitė',
            'leaveTypeName' => 'Kasmetinės atostogos',
            'leaveFrom' => '2026-12-01',
            'leaveTo' => '2026-12-02',
            'leaveWorkingDays' => 2,
            'periodFrom' => '2026-09-01',
            'periodTo' => '2026-11-30',
            'periodEarnings' => 14182.72,
            'periodEarningsRaw' => 14882.72,
            'periodExcludedPay' => 700.00,
            'periodWorkedDays' => 57.00,
            'periodExcludedDays' => 5.00,
            'dailyVdu' => 248.8196,
            'gross' => 497.64,
            'months' => [[
                'label' => '2026-10',
                'gross_raw' => 5000.00,
                'excluded_pay' => 400.00,
                'includable_pay' => 4600.00,
                'worked_days' => 20.00,
                'excluded_days' => 2.00,
            ]],
            'exclusions' => [[
                'type' => 'Kasmetinės atostogos',
                'date_from' => '2026-10-06',
                'date_to' => '2026-10-07',
                'days' => 2,
                'amount' => 400,
                'reason' => 'Leave pay / non-worked time (excluded from VDU)',
            ]],
            'sourceLabel' => 'From payroll',
            'generatedAt' => '2026-12-18 09:00',
            'docTitle' => 'Atostoginių / vidutinio darbo užmokesčio skaičiavimas',
            'sectionMonthly' => 'Mėnesių suvestinė / Monthly summary',
            't' => [
                'company_code' => 'Company code',
                'working_days' => 'working days',
                'day' => 'day',
                'payment' => 'Payment (gross)',
                'average_wage' => 'Average wage',
                'no_months' => 'No monthly data.',
                'rule_note' => 'Rule note',
                'footer' => 'Generated',
            ],
        ])->render();

        $this->assertStringContainsString('Atostoginių / vidutinio darbo užmokesčio skaičiavimas', $html);
        $this->assertStringContainsString('Average wage', $html);
        $this->assertStringContainsString('14182.72', $html);
        $this->assertStringContainsString('Excluded', $html);
        $this->assertStringNotContainsString('VDU', $html);
        $this->assertStringNotContainsString('calculation period', $html);
        $this->assertStringNotContainsString('Išskirti laikotarpiai', $html);
        $this->assertStringNotContainsString('2026-10-06', $html);
    }
}
