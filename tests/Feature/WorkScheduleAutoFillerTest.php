<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Models\Employee;
use App\Models\LtHoliday;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleEntry;
use App\Services\WorkScheduleAutoFiller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class WorkScheduleAutoFillerTest extends TestCase
{
    use RefreshDatabase;

    public function test_ensure_month_creates_schedule_and_skips_holiday_hours(): void
    {
        $employee = Employee::query()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
            'working_time_percentage' => 25,
        ]);

        LtHoliday::query()->firstOrCreate(
            ['recurrence_key' => 'fixed:12:25'],
            ['name' => 'Kalėdos', 'month' => 12, 'day' => 25],
        );

        $result = WorkScheduleAutoFiller::ensureMonth($employee, 2026, 12, onlyEmptyDays: true);

        $this->assertTrue($result['schedule_created']);
        $this->assertGreaterThan(20, $result['entries_created']);

        $christmas = WorkScheduleEntry::query()
            ->whereHas('workSchedule', fn ($q) => $q->where('employee_id', $employee->getKey()))
            ->whereDate('work_date', '2026-12-25')
            ->first();

        $this->assertNotNull($christmas);
        $this->assertTrue((bool) $christmas->is_not_working_day);
        $this->assertSame(0.0, (float) $christmas->hours);

        $weekday = WorkScheduleEntry::query()
            ->whereHas('workSchedule', fn ($q) => $q->where('employee_id', $employee->getKey()))
            ->whereDate('work_date', '2026-12-01')
            ->first();

        $this->assertNotNull($weekday);
        $this->assertFalse((bool) $weekday->is_not_working_day);
        $this->assertSame(2.0, (float) $weekday->hours);
    }

    public function test_ensure_month_does_not_overwrite_existing_days(): void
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
            'month' => 4,
        ]);
        $schedule->entries()->create([
            'work_date' => '2026-04-01',
            'hours' => 5,
            'actual_hours' => 5,
            'is_not_working_day' => false,
        ]);

        $result = WorkScheduleAutoFiller::ensureMonth($employee, 2026, 4, onlyEmptyDays: true);

        $this->assertFalse($result['schedule_created']);
        $this->assertGreaterThan(0, $result['entries_created']);

        $kept = WorkScheduleEntry::query()
            ->where('work_schedule_id', $schedule->getKey())
            ->whereDate('work_date', '2026-04-01')
            ->first();

        $this->assertSame(5.0, (float) $kept->hours);
    }

    public function test_backfill_from_april_2026_creates_months(): void
    {
        $employee = Employee::query()->create([
            'name' => 'Loreta',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
            'working_time_percentage' => 100,
        ]);

        $stats = WorkScheduleAutoFiller::backfill(
            Carbon::parse('2026-04-01'),
            Carbon::parse('2026-05-01'),
            [$employee->getKey()],
            onlyEmptyDays: true,
        );

        $this->assertSame(1, $stats['employees']);
        $this->assertSame(2, $stats['schedules_created']);
        $this->assertSame(2, WorkSchedule::query()->where('employee_id', $employee->getKey())->count());
    }
}
