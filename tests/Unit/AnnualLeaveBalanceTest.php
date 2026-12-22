<?php

namespace Tests\Unit;

use App\Enums\EmployeeContractStatus;
use App\Enums\EmployeeStatus;
use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Services\AnnualLeaveBalance;
use App\Services\AnnualLeaveCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnnualLeaveBalanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AnnualLeaveBalance::flush();
    }

    public function test_register_balances_and_the_yearly_ten_day_reminder(): void
    {
        $annual = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);
        $parent = LeaveRequestType::query()->create([
            'name' => 'Tėvadienis / Mamadienis',
            'timesheet_code' => 'M',
        ]);

        $deividas = $this->employee('Deividas', 'Arman', '2025-03-03');
        $this->leave($deividas, $annual, '2026-06-02', '2026-06-21');
        $this->leave($deividas, $annual, '2026-08-07', '2026-08-14');
        $this->leave($deividas, $annual, '2026-10-12', '2026-10-14');
        $this->leave($deividas, $annual, '2026-11-16', '2026-11-18');

        $balance = AnnualLeaveBalance::for($deividas, '2026-12-15');
        $this->assertSame(40, $balance['entitlement_days']);
        $this->assertSame(26, $balance['used_days']);
        $this->assertSame(14, $balance['remaining_days']);
        $this->assertSame(26, $balance['used_this_calendar_year']);
        $this->assertGreaterThanOrEqual(10, $balance['longest_uninterrupted_this_year']);
        $this->assertTrue($balance['year_requirement_met']);
        $this->assertFalse(AnnualLeaveBalance::shouldWarn($deividas, '2026-12-15'));

        $zaneta = $this->employee('Žaneta', 'Jocienė', '2026-05-09');
        $this->leave($zaneta, $annual, '2026-08-10', '2026-08-13');
        $this->leave($zaneta, $annual, '2026-10-06', '2026-10-06');
        $this->leave($zaneta, $parent, '2026-08-14', '2026-08-14');

        $zanetaBalance = AnnualLeaveBalance::for($zaneta, '2026-12-15');
        $this->assertSame(20, $zanetaBalance['entitlement_days']);
        $this->assertSame(5, $zanetaBalance['used_days']);
        $this->assertSame(15, $zanetaBalance['remaining_days']);
        $this->assertSame(5, $zanetaBalance['used_this_calendar_year']);
        $this->assertSame(4, $zanetaBalance['longest_uninterrupted_this_year']);
        $this->assertFalse($zanetaBalance['year_requirement_met']);
        $this->assertTrue(AnnualLeaveBalance::shouldWarn($zaneta, '2026-12-15'));

        // Form summary must use proportional accrual (not full 20 for a mid-year hire).
        $summary = AnnualLeaveBalance::summary($zaneta, '2026-12-15');
        $this->assertStringNotContainsString('used of 20)', $summary);
        $this->assertStringContainsString('accrued)', $summary);
        $this->assertStringContainsString('longest block 4 d.', $summary);

        // Split short blocks still do not satisfy the continuous 10-day rule.
        $this->leave($zaneta, $annual, '2026-12-01', '2026-12-07');
        AnnualLeaveBalance::flush();
        $zaneta->unsetRelation('leaveRequests');
        $stillShort = AnnualLeaveBalance::for($zaneta->fresh(), '2026-12-15');
        $this->assertSame(10, $stillShort['used_this_calendar_year']);
        $this->assertLessThan(10, $stillShort['longest_uninterrupted_this_year']);
        $this->assertTrue(AnnualLeaveBalance::shouldWarn($zaneta->fresh(), '2026-12-15'));

        // 10 uninterrupted working days in one block (Mon–Fri × 2).
        $this->leave($zaneta, $annual, '2026-09-07', '2026-09-18');
        AnnualLeaveBalance::flush();
        $zaneta->unsetRelation('leaveRequests');
        $met = AnnualLeaveBalance::for($zaneta->fresh(), '2026-12-15');
        $this->assertGreaterThanOrEqual(10, $met['longest_uninterrupted_this_year']);
        $this->assertFalse(AnnualLeaveBalance::shouldWarn($zaneta->fresh(), '2026-12-15'));
        $this->assertTrue(AnnualLeaveBalance::shouldWarn($zaneta->fresh(), '2027-01-15'));
    }

    public function test_a_public_holiday_inside_leave_is_not_a_used_working_day(): void
    {
        $annual = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);
        $employee = $this->employee('Kristina', 'Arman', '2026-05-20');
        $this->leave($employee, $annual, '2026-06-22', '2026-06-26');

        $balance = AnnualLeaveBalance::for($employee, '2026-12-15');
        $this->assertSame(4, $balance['used_days']);
        $this->assertSame(16, $balance['remaining_days']);
    }

    public function test_termination_records_proportional_unused_leave(): void
    {
        $annual = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);
        $zaneta = $this->employee('Žaneta', 'Jocienė', '2026-05-09');
        $this->leave($zaneta, $annual, '2026-08-10', '2026-08-13');
        $this->leave($zaneta, $annual, '2026-10-06', '2026-10-06');
        $this->leave($zaneta, $annual, '2026-12-16', '2026-12-18');

        $snapshot = AnnualLeaveBalance::unusedAtTermination($zaneta, '2026-12-15');
        $this->assertTrue($snapshot['ok']);
        $this->assertEqualsWithDelta(12.11, $snapshot['accrued_days'], 0.001);
        $this->assertEqualsWithDelta(5.0, $snapshot['used_days'], 0.001);
        $this->assertEqualsWithDelta(7.11, $snapshot['unused_days'], 0.001);

        $finishedYear = $this->employee('Deividas', 'Arman', '2025-03-03');
        $full = AnnualLeaveBalance::unusedAtTermination($finishedYear, '2026-03-02');
        $this->assertEqualsWithDelta(20.0, $full['unused_days'], 0.001);

        $nextDay = AnnualLeaveBalance::unusedAtTermination($finishedYear, '2026-03-03');
        $this->assertEqualsWithDelta(20.05, $nextDay['accrued_days'], 0.001);

        $leapStart = $this->employee('Kristina', 'Arman', '2023-03-01');
        $oneDay = AnnualLeaveBalance::unusedAtTermination($leapStart, '2023-03-01');
        $this->assertEqualsWithDelta(round(20 / 366, 2), $oneDay['accrued_days'], 0.001);

        $listed = AnnualLeaveCalculator::calculate($zaneta, '2026-12-15');
        $this->assertSame($snapshot['accrued_days'], $listed['accrued_days']);
        $this->assertSame($snapshot['used_days'], $listed['used_days']);
        $this->assertSame($snapshot['unused_days'], $listed['available_days']);
    }

    public function test_work_start_date_wins_over_an_earlier_contract_date(): void
    {
        $annual = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);
        $kristina = $this->employee('Kristina', 'Arman', '2026-05-20');
        EmployeeContract::query()->create([
            'employee_id' => $kristina->getKey(),
            'status' => EmployeeContractStatus::Signed,
            'sign_date' => '2026-05-09',
            'effective_date_from' => '2026-05-09',
            'base_salary' => 2000,
        ]);
        $this->leave($kristina, $annual, '2026-08-07', '2026-08-14');
        $this->leave($kristina, $annual, '2026-11-16', '2026-11-18');
        $this->leave($kristina, $annual, '2026-12-21', '2026-12-31');

        $listed = AnnualLeaveCalculator::calculate($kristina, '2026-12-22');
        $termination = AnnualLeaveBalance::unusedAtTermination($kristina, '2026-12-22');

        $this->assertTrue($listed['ok']);
        $this->assertSame('2026-05-20', $listed['contract_start']);
        $this->assertSame(217, $listed['employment_days']);
        $this->assertEqualsWithDelta(11.89, $listed['accrued_days'], 0.001);
        $this->assertEqualsWithDelta(11.0, $listed['used_days'], 0.001);
        $this->assertEqualsWithDelta(0.89, $listed['available_days'], 0.001);
        $this->assertSame($listed['accrued_days'], $termination['accrued_days']);
        $this->assertSame($listed['used_days'], $termination['used_days']);
        $this->assertSame($listed['available_days'], $termination['unused_days']);
    }

    public function test_archived_employees_keep_the_balance_without_the_yearly_reminder(): void
    {
        $annual = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);
        $employee = $this->employee('Loreta', 'Arman', '2025-03-03', EmployeeStatus::Inactive);
        $this->leave($employee, $annual, '2026-06-02', '2026-06-04');

        $balance = AnnualLeaveBalance::for($employee, '2026-12-15');
        $this->assertSame(3, $balance['used_days']);
        $this->assertFalse(AnnualLeaveBalance::shouldWarn($employee, '2026-12-15'));
    }

    private function employee(
        string $name,
        string $surname,
        string $start,
        EmployeeStatus $status = EmployeeStatus::Active,
    ): Employee {
        return Employee::query()->create([
            'name' => $name,
            'surname' => $surname,
            'status' => $status,
            'contract_start_date' => $start,
        ]);
    }

    private function leave(Employee $employee, LeaveRequestType $type, string $from, string $to): void
    {
        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => $from,
            'date_to' => $to,
            'status' => LeaveRequestStatus::Confirmed,
        ]);
    }
}
