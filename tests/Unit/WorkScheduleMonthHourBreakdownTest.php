<?php

namespace Tests\Unit;

use App\Enums\BusinessTripPaymentStatus;
use App\Enums\BusinessTripRequestStatus;
use App\Enums\LeaveRequestStatus;
use App\Models\BusinessTripDailyAllowance;
use App\Models\BusinessTripRequest;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleEntry;
use App\Services\WorkScheduleMonthHourBreakdown;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkScheduleMonthHourBreakdownTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        WorkScheduleMonthHourBreakdown::clearCache();
    }

    public function test_trip_and_kids_hours_stay_in_attendance_actuals_while_vacation_and_sick_do_not(): void
    {
        $employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
        ]);

        $schedule = WorkSchedule::query()->create([
            'employee_id' => $employee->getKey(),
            'year' => 2026,
            'month' => 3,
        ]);

        // Mon–Fri plan 8h; actuals zeroed on absence/trip/kids days (common mistake for trips).
        $this->day($schedule, '2026-03-02', 8, 8); // work
        $this->day($schedule, '2026-03-03', 8, 0); // vacation
        $this->day($schedule, '2026-03-04', 8, 0); // sick
        $this->day($schedule, '2026-03-05', 8, 0); // kids
        $this->day($schedule, '2026-03-06', 8, 0); // trip

        $vacation = LeaveRequestType::query()->create(['name' => 'Kasmetinės atostogos']);
        $sick = LeaveRequestType::query()->create(['name' => 'Nedarbingumas']);
        $kids = LeaveRequestType::query()->create(['name' => 'Tėvadienis / Mamadienis']);

        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'date_from' => '2026-03-03',
            'date_to' => '2026-03-03',
            'leave_request_type_id' => $vacation->getKey(),
            'status' => LeaveRequestStatus::Confirmed,
        ]);
        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'date_from' => '2026-03-04',
            'date_to' => '2026-03-04',
            'leave_request_type_id' => $sick->getKey(),
            'status' => LeaveRequestStatus::Confirmed,
        ]);
        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'date_from' => '2026-03-05',
            'date_to' => '2026-03-05',
            'leave_request_type_id' => $kids->getKey(),
            'status' => LeaveRequestStatus::Confirmed,
        ]);

        $allowance = BusinessTripDailyAllowance::query()->create([
            'list_number' => 1,
            'sort_order' => 1,
            'country' => 'Lenkija',
            'daily_rate' => 50,
        ]);
        BusinessTripRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'business_trip_daily_allowance_id' => $allowance->getKey(),
            'country_name' => 'Lenkija',
            'daily_rate' => 50,
            'date_from' => '2026-03-06',
            'date_to' => '2026-03-06',
            'calendar_days' => 1,
            'payable_units' => 1,
            'amount' => 50,
            'status' => BusinessTripRequestStatus::Confirmed,
            'payment_status' => BusinessTripPaymentStatus::Unpaid,
        ]);

        $schedule->load('entries');
        $breakdown = WorkScheduleMonthHourBreakdown::for($schedule);

        $this->assertEqualsWithDelta(8.0, $breakdown['vacation_hours'], 0.001);
        $this->assertEqualsWithDelta(8.0, $breakdown['sick_hours'], 0.001);
        $this->assertEqualsWithDelta(8.0, $breakdown['kids_hours'], 0.001);
        $this->assertEqualsWithDelta(8.0, $breakdown['business_trip_hours'], 0.001);
        $this->assertEqualsWithDelta(8.0, $breakdown['raw_actual_hours'], 0.001);
        // List: work 8 + kids 8 + trip 8 = 24; vacation/sick stay 0.
        $this->assertEqualsWithDelta(24.0, $breakdown['attendance_actual_hours'], 0.001);
        // Payroll: work 8 + trip 8 = 16 (kids remain unworked for leave pay).
        $this->assertEqualsWithDelta(16.0, $breakdown['payroll_actual_hours'], 0.001);

        $summary = WorkSchedule::monthSummaryForEmployee((int) $employee->getKey(), 2026, 3);
        $this->assertEqualsWithDelta(16.0, $summary['actual_hours'], 0.001);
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
