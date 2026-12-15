<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\LeaveRequestStatus;
use App\Models\Document;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RefreshEmployeeLeaveRegisterTest extends TestCase
{
    use RefreshDatabase;

    public function test_removes_the_unregistered_august_leave_and_stores_the_register(): void
    {
        Storage::fake('public');
        User::factory()->create();
        $annual = LeaveRequestType::query()->create(['name' => 'Kasmetinės atostogos']);
        LeaveRequestType::query()->create(['name' => 'Tėvadienis / Mamadienis']);

        $deividas = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
        ]);
        $zaneta = Employee::query()->create([
            'name' => 'Žaneta',
            'surname' => 'Jocienė',
            'status' => EmployeeStatus::Active,
        ]);

        $august = WorkSchedule::query()->create([
            'employee_id' => $deividas->getKey(),
            'year' => 2026,
            'month' => 8,
        ]);
        $august->syncEntriesFromForm([
            ['work_date' => '2026-08-07', 'hours' => 8, 'actual_hours' => 0],
            ['work_date' => '2026-08-26', 'hours' => 8, 'actual_hours' => 0],
            ['work_date' => '2026-08-27', 'hours' => 8, 'actual_hours' => 3],
        ]);

        LeaveRequest::query()->create([
            'employee_id' => $deividas->getKey(),
            'leave_request_type_id' => $annual->getKey(),
            'date_from' => '2026-08-07',
            'date_to' => '2026-08-14',
            'payment_gross' => 1165.74,
            'status' => LeaveRequestStatus::Confirmed,
        ]);
        LeaveRequest::query()->create([
            'employee_id' => $deividas->getKey(),
            'leave_request_type_id' => $annual->getKey(),
            'date_from' => '2026-08-26',
            'date_to' => '2026-08-28',
            'status' => LeaveRequestStatus::Confirmed,
        ]);
        $parentDay = LeaveRequestType::query()->where('name', 'Tėvadienis / Mamadienis')->firstOrFail();
        LeaveRequest::query()->create([
            'employee_id' => $zaneta->getKey(),
            'leave_request_type_id' => $parentDay->getKey(),
            'date_from' => '2026-08-14',
            'date_to' => '2026-08-14',
            'payment_gross' => 235.13,
            'status' => LeaveRequestStatus::Confirmed,
        ]);

        $migration = require database_path('migrations/2026_12_15_120000_refresh_employee_leave_register.php');
        $this->app['env'] = 'local';
        $migration->up();
        $migration->up();
        $this->app['env'] = 'testing';

        $this->assertFalse(
            LeaveRequest::query()
                ->where('employee_id', $deividas->getKey())
                ->whereDate('date_from', '2026-08-26')
                ->exists()
        );
        $this->assertTrue(
            LeaveRequest::query()
                ->where('employee_id', $deividas->getKey())
                ->whereDate('date_from', '2026-08-07')
                ->exists()
        );
        $this->assertTrue(
            LeaveRequest::query()
                ->where('employee_id', $zaneta->getKey())
                ->whereDate('date_from', '2026-08-14')
                ->exists()
        );

        $entries = [];
        foreach ($august->entries()->get() as $entry) {
            if ($entry instanceof WorkScheduleEntry) {
                $entries[Carbon::parse($entry->work_date)->toDateString()] = $entry;
            }
        }
        $this->assertEqualsWithDelta(0.0, (float) $entries['2026-08-07']->actual_hours, 0.001);
        $this->assertEqualsWithDelta(8.0, (float) $entries['2026-08-26']->actual_hours, 0.001);
        $this->assertEqualsWithDelta(3.0, (float) $entries['2026-08-27']->actual_hours, 0.001);

        $deividas->refresh();
        $this->assertSame('2025-03-03', Carbon::parse($deividas->contract_start_date)->toDateString());
        $this->assertSame(
            1,
            Document::query()->where('name', 'Darbuotojų atostogų registras (2026-12-14)')->count()
        );
    }
}
