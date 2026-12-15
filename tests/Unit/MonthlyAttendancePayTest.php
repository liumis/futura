<?php

namespace Tests\Unit;

use App\Enums\EmployeeContractStatus;
use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleEntry;
use App\Services\MonthlyAttendancePay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonthlyAttendancePayTest extends TestCase
{
    use RefreshDatabase;

    public function test_worked_days_are_prorated_and_confirmed_leave_is_added_back(): void
    {
        $employee = $this->employeeWithSalary(1600);
        $schedule = WorkSchedule::query()->create([
            'employee_id' => $employee->getKey(),
            'year' => 2026,
            'month' => 12,
        ]);
        $this->day($schedule, '2026-12-01', 8, 8);
        $this->day($schedule, '2026-12-02', 8, 0);

        $annual = LeaveRequestType::query()->create(['name' => 'Kasmetinės atostogos']);
        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'date_from' => '2026-12-02',
            'date_to' => '2026-12-02',
            'leave_request_type_id' => $annual->getKey(),
            'payment_gross' => 50,
            'status' => LeaveRequestStatus::Confirmed,
        ]);

        $pay = MonthlyAttendancePay::forEmployee($employee, 2026, 12);

        $this->assertEqualsWithDelta(800.0, $pay['worked_pay'], 0.001);
        $this->assertEqualsWithDelta(50.0, $pay['holiday'], 0.001);
        $this->assertEqualsWithDelta(850.0, $pay['base_salary'], 0.001);
        $this->assertSame(1, $pay['actual_working_days']);
        $this->assertSame(2, $pay['planned_working_days']);
        $this->assertStringContainsString('1/2 working days', $pay['summary']);
    }

    public function test_leave_still_marked_as_worked_is_not_paid_twice(): void
    {
        $employee = $this->employeeWithSalary(1600);
        $schedule = WorkSchedule::query()->create([
            'employee_id' => $employee->getKey(),
            'year' => 2026,
            'month' => 12,
        ]);
        $this->day($schedule, '2026-12-01', 8, 8);
        $this->day($schedule, '2026-12-02', 8, 8);

        $annual = LeaveRequestType::query()->create(['name' => 'Kasmetinės atostogos']);
        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'date_from' => '2026-12-02',
            'date_to' => '2026-12-02',
            'leave_request_type_id' => $annual->getKey(),
            'payment_gross' => 50,
            'status' => LeaveRequestStatus::Confirmed,
        ]);

        $pay = MonthlyAttendancePay::forEmployee($employee, 2026, 12);

        $this->assertEqualsWithDelta(1600.0, $pay['worked_pay'], 0.001);
        $this->assertEqualsWithDelta(0.0, $pay['holiday'], 0.001);
        $this->assertEqualsWithDelta(1600.0, $pay['base_salary'], 0.001);
    }

    public function test_without_a_schedule_the_contract_salary_is_used(): void
    {
        $employee = $this->employeeWithSalary(496);

        $pay = MonthlyAttendancePay::forEmployee($employee, 2026, 12);

        $this->assertFalse($pay['has_schedule']);
        $this->assertEqualsWithDelta(496.0, $pay['base_salary'], 0.001);
        $this->assertStringContainsString('No work schedule', $pay['summary']);
    }

    private function employeeWithSalary(float $salary): Employee
    {
        $employee = Employee::query()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
            'email' => 'kristina-pay@example.com',
        ]);

        EmployeeContract::query()->create([
            'employee_id' => $employee->getKey(),
            'sign_date' => '2026-05-20',
            'effective_date_from' => '2026-05-20',
            'base_salary' => $salary,
            'status' => EmployeeContractStatus::Signed,
        ]);

        return $employee;
    }

    private function day(WorkSchedule $schedule, string $date, float $hours, float $actual): void
    {
        WorkScheduleEntry::query()->create([
            'work_schedule_id' => $schedule->getKey(),
            'work_date' => $date,
            'hours' => $hours,
            'actual_hours' => $actual,
            'is_not_working_day' => $hours <= 0,
        ]);
    }
}
