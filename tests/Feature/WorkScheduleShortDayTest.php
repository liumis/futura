<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\LtHoliday;
use App\Models\WorkSchedule;
use App\Services\WorkScheduleGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkScheduleShortDayTest extends TestCase
{
    use RefreshDatabase;

    public function test_day_before_a_public_holiday_is_one_hour_shorter(): void
    {
        $employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
            'working_time_percentage' => 100,
        ]);

        $byDate = collect(WorkScheduleGenerator::forEmployeeMonth($employee, 2026, 12))
            ->keyBy('work_date');

        $this->assertSame(8.0, $byDate['2026-12-01']['hours']);
        $this->assertSame(7.0, $byDate['2026-12-23']['hours']);
        $this->assertSame(0.0, $byDate['2026-12-24']['hours']);
        $this->assertTrue($byDate['2026-12-24']['is_not_working_day']);
        $this->assertSame(0.0, $byDate['2026-12-25']['hours']);
        $this->assertSame(7.0, $byDate['2026-12-31']['hours']);
        $this->assertSame(166.0, round((float) $byDate->sum('hours'), 2));
    }

    public function test_friday_before_a_monday_holiday_stays_a_full_day(): void
    {
        $employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
            'working_time_percentage' => 100,
        ]);

        $byDate = collect(WorkScheduleGenerator::forEmployeeMonth($employee, 2026, 7))
            ->keyBy('work_date');

        $this->assertSame(8.0, $byDate['2026-07-03']['hours']);
        $this->assertSame(0.0, $byDate['2026-07-06']['hours']);
    }

    public function test_part_time_day_before_a_holiday_loses_one_hour(): void
    {
        $employee = Employee::query()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
            'working_time_percentage' => 25,
        ]);

        $byDate = collect(WorkScheduleGenerator::forEmployeeMonth($employee, 2026, 12))
            ->keyBy('work_date');

        $this->assertSame(2.0, $byDate['2026-12-01']['hours']);
        $this->assertSame(1.0, $byDate['2026-12-23']['hours']);
        $this->assertSame(0.0, $byDate['2026-12-24']['hours']);
    }

    public function test_june_and_november_norms_match_the_2026_calendar(): void
    {
        $employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
            'working_time_percentage' => 100,
        ]);

        $june = collect(WorkScheduleGenerator::forEmployeeMonth($employee, 2026, 6));
        $november = collect(WorkScheduleGenerator::forEmployeeMonth($employee, 2026, 11));

        $this->assertSame(0.0, $june->firstWhere('work_date', '2026-06-24')['hours']);
        $this->assertSame(7.0, $june->firstWhere('work_date', '2026-06-23')['hours']);
        $this->assertSame(8.0, $june->firstWhere('work_date', '2026-06-01')['hours']);
        $this->assertSame(167.0, round((float) $june->sum('hours'), 2));
        $this->assertSame(21, $june->where('hours', '>', 0)->count());

        $this->assertSame(0.0, $november->firstWhere('work_date', '2026-11-02')['hours']);
        $this->assertSame(160.0, round((float) $november->sum('hours'), 2));
        $this->assertSame(20, $november->where('hours', '>', 0)->count());

        $april = collect(WorkScheduleGenerator::forEmployeeMonth($employee, 2026, 4));
        $this->assertSame(0.0, $april->firstWhere('work_date', '2026-04-06')['hours']);
        $this->assertSame(7.0, $april->firstWhere('work_date', '2026-04-30')['hours']);
        $this->assertSame(167.0, round((float) $april->sum('hours'), 2));
        $this->assertSame(21, $april->where('hours', '>', 0)->count());
    }

    public function test_stored_holiday_that_still_has_working_hours_is_cleared(): void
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
            'month' => 6,
        ]);
        $jonines = $schedule->entries()->create([
            'work_date' => '2026-06-24',
            'hours' => 8,
            'actual_hours' => 8,
            'is_not_working_day' => false,
        ]);
        $workedHoliday = $schedule->entries()->create([
            'work_date' => '2026-11-02',
            'hours' => 8,
            'actual_hours' => 3,
            'is_not_working_day' => false,
        ]);
        $ordinary = $schedule->entries()->create([
            'work_date' => '2026-06-01',
            'hours' => 8,
            'actual_hours' => 8,
            'is_not_working_day' => false,
        ]);

        $updated = WorkScheduleGenerator::clearStoredHolidayWorkDays();

        $this->assertSame(2, $updated);
        $jonines->refresh();
        $this->assertSame(0.0, (float) $jonines->hours);
        $this->assertSame(0.0, (float) $jonines->actual_hours);
        $this->assertTrue((bool) $jonines->is_not_working_day);
        $workedHoliday->refresh();
        $this->assertSame(0.0, (float) $workedHoliday->hours);
        $this->assertSame(3.0, (float) $workedHoliday->actual_hours);
        $this->assertSame(8.0, (float) $ordinary->refresh()->hours);
        $this->assertSame(0, WorkScheduleGenerator::clearStoredHolidayWorkDays());
    }

    public function test_stored_full_days_before_holidays_are_shortened_and_manual_days_stay(): void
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
            'month' => 12,
        ]);
        $full = $schedule->entries()->create([
            'work_date' => '2026-12-23',
            'hours' => 8,
            'actual_hours' => 8,
            'is_not_working_day' => false,
        ]);
        $manual = $schedule->entries()->create([
            'work_date' => '2026-12-22',
            'hours' => 5,
            'actual_hours' => 5,
            'is_not_working_day' => false,
        ]);
        $this->seedHoliday('Šeštadienio šventė', 12, 19);
        $alreadyShort = $schedule->entries()->create([
            'work_date' => '2026-12-18',
            'hours' => 7,
            'actual_hours' => 9,
            'is_not_working_day' => false,
        ]);

        $updated = WorkScheduleGenerator::shortenStoredDaysBeforeHolidays();

        $this->assertSame(1, $updated);
        $this->assertSame(7.0, (float) $full->refresh()->hours);
        $this->assertSame(7.0, (float) $full->actual_hours);
        $this->assertSame(5.0, (float) $manual->refresh()->hours);
        $this->assertSame(7.0, (float) $alreadyShort->refresh()->hours);
        $this->assertSame(9.0, (float) $alreadyShort->actual_hours);
        $this->assertSame(0, WorkScheduleGenerator::shortenStoredDaysBeforeHolidays());
    }

    private function seedHoliday(string $name, int $month, int $day): void
    {
        LtHoliday::query()->create([
            'name' => $name,
            'month' => $month,
            'day' => $day,
        ]);
    }
}
