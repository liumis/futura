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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportEmployeeLeaves2026MigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_register_leaves_idempotently_and_clears_schedule_hours(): void
    {
        Storage::fake('public');
        User::factory()->create();
        foreach (['Kasmetinės atostogos', 'Tėvadienis / Mamadienis'] as $type) {
            LeaveRequestType::query()->firstOrCreate(['name' => $type]);
        }
        $employees = [];
        foreach ([['Deividas', 'Arman'], ['Žaneta', 'Jocienė'], ['Kristina', 'Arman']] as [$name, $surname]) {
            $employees[$name] = Employee::query()->create(['name' => $name, 'surname' => $surname, 'status' => EmployeeStatus::Active]);
        }

        $august = WorkSchedule::query()->create(['employee_id' => $employees['Deividas']->getKey(), 'year' => 2026, 'month' => 8]);
        $august->syncEntriesFromForm([
            ['work_date' => '2026-08-07', 'hours' => 8, 'actual_hours' => 8],
            ['work_date' => '2026-08-14', 'hours' => 8, 'actual_hours' => 8],
            ['work_date' => '2026-08-08', 'hours' => 0, 'actual_hours' => 0, 'is_not_working_day' => true],
            ['work_date' => '2026-08-17', 'hours' => 8, 'actual_hours' => 8],
        ]);

        $annualId = LeaveRequestType::query()->where('name', 'Kasmetinės atostogos')->value('id');
        LeaveRequest::query()->create([
            'employee_id' => $employees['Deividas']->getKey(),
            'leave_request_type_id' => $annualId,
            'date_from' => '2026-08-07',
            'date_to' => '2026-08-17',
            'comment' => 'test',
            'status' => LeaveRequestStatus::Confirmed,
        ]);
        $kept = LeaveRequest::query()->create([
            'employee_id' => $employees['Deividas']->getKey(),
            'leave_request_type_id' => $annualId,
            'date_from' => '2026-08-26',
            'date_to' => '2026-08-28',
            'status' => LeaveRequestStatus::Confirmed,
        ]);

        $migration = require database_path('migrations/2026_12_14_115000_import_employee_leaves_2026.php');
        $this->app['env'] = 'local';
        $migration->up();
        $migration->up();
        $this->app['env'] = 'testing';

        $this->assertSame(11, LeaveRequest::query()->count());
        $this->assertTrue(LeaveRequest::query()->whereKey($kept->getKey())->exists());
        $this->assertFalse(LeaveRequest::query()->where('comment', 'test')->exists());

        $october = LeaveRequest::query()
            ->where('employee_id', $employees['Deividas']->getKey())
            ->whereDate('date_from', '2026-10-12')
            ->firstOrFail();
        $this->assertSame('2026-10-14', $october->date_to->toDateString());
        $this->assertEqualsWithDelta(542.85, (float) $october->payment_gross, 0.001);

        $entries = $august->entries()->get()->keyBy(fn ($entry) => $entry->work_date->toDateString());
        $this->assertEqualsWithDelta(0.0, (float) $entries['2026-08-07']->actual_hours, 0.001);
        $this->assertEqualsWithDelta(8.0, (float) $entries['2026-08-07']->hours, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $entries['2026-08-14']->actual_hours, 0.001);
        $this->assertEqualsWithDelta(8.0, (float) $entries['2026-08-17']->actual_hours, 0.001);

        $this->assertSame(4, Document::query()->whereHas('documentType', fn ($q) => $q->where('name', 'Kasmetinės atostogos'))->count());
    }
}
