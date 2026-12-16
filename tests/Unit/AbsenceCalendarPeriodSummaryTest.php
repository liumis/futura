<?php

namespace Tests\Unit;

use App\Enums\EmployeeStatus;
use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleEntry;
use App\Services\AbsenceCalendarPeriodSummary;
use App\Services\AnnualLeaveCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AbsenceCalendarPeriodSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_summarizes_worked_hours_and_annual_leave_for_month(): void
    {
        $employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
            'working_time_percentage' => 100,
        ]);

        $schedule = WorkSchedule::query()->create([
            'employee_id' => $employee->getKey(),
            'year' => 2026,
            'month' => 11,
        ]);

        WorkScheduleEntry::query()->create([
            'work_schedule_id' => $schedule->getKey(),
            'work_date' => '2026-11-02',
            'hours' => 8,
            'actual_hours' => 8,
            'is_not_working_day' => false,
        ]);
        WorkScheduleEntry::query()->create([
            'work_schedule_id' => $schedule->getKey(),
            'work_date' => '2026-11-03',
            'hours' => 8,
            'actual_hours' => 7.5,
            'is_not_working_day' => false,
        ]);

        $type = LeaveRequestType::query()->create([
            'name' => AnnualLeaveCalculator::ANNUAL_LEAVE_TYPE_NAME,
            'color' => '#2563eb',
        ]);

        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => '2026-11-16',
            'date_to' => '2026-11-18',
            'status' => LeaveRequestStatus::Confirmed,
        ]);

        $summary = AbsenceCalendarPeriodSummary::forEmployee(
            $employee,
            '2026-11-01',
            '2026-11-30',
        );

        $this->assertSame(2, $summary['worked_days']);
        $this->assertSame(15.5, $summary['worked_hours']);
        $this->assertSame(3.0, $summary['annual_leave_days']);
        $this->assertSame('2026-11', $summary['period_label']);
    }
}
