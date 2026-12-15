<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\LeaveRequestStatus;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use App\Models\WorkSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportKristinaCareSickLeaveTest extends TestCase
{
    use RefreshDatabase;

    public function test_imports_kristina_care_periods_and_clears_worked_hours(): void
    {
        Storage::fake('public');
        $deividas = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
        ]);
        User::factory()->create([
            'name' => 'Liudas',
            'surname' => 'Markevičius',
        ]);
        $kristina = Employee::query()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
        ]);
        $october = WorkSchedule::query()->create([
            'employee_id' => $kristina->getKey(),
            'year' => 2026,
            'month' => 10,
        ]);
        $october->syncEntriesFromForm([
            ['work_date' => '2026-10-06', 'hours' => 4, 'actual_hours' => 4],
            ['work_date' => '2026-10-09', 'hours' => 4, 'actual_hours' => 4],
            ['work_date' => '2026-10-10', 'hours' => 0, 'actual_hours' => 0, 'is_not_working_day' => true],
            ['work_date' => '2026-10-12', 'hours' => 4, 'actual_hours' => 4],
            ['work_date' => '2026-10-14', 'hours' => 4, 'actual_hours' => 4],
        ]);

        $migration = require database_path('migrations/2026_12_15_101500_import_kristina_care_sick_leaves_2026.php');
        $this->app['env'] = 'local';
        $migration->up();
        $migration->up();
        $this->app['env'] = 'testing';

        $type = LeaveRequestType::query()->where('name', 'Nedarbingumas ligoniui slaugyti')->firstOrFail();
        $this->assertSame('NS', $type->timesheet_code);

        $leaves = LeaveRequest::query()->orderBy('date_from')->get();
        $this->assertCount(2, $leaves);
        $this->assertSame('2026-10-06', $leaves[0]->date_from->toDateString());
        $this->assertSame('2026-10-09', $leaves[0]->date_to->toDateString());
        $this->assertSame('2026-10-10', $leaves[1]->date_from->toDateString());
        $this->assertSame('2026-10-13', $leaves[1]->date_to->toDateString());
        $this->assertSame(LeaveRequestStatus::Confirmed, $leaves[0]->status);
        $this->assertNull($leaves[0]->payment_gross);
        $this->assertSame((int) $deividas->getKey(), (int) $leaves[0]->confirmed_by);
        $this->assertStringContainsString('DK345007', (string) $leaves[0]->comment);

        $entries = $october->entries()->get()->keyBy(fn ($entry) => $entry->work_date->toDateString());
        $this->assertEqualsWithDelta(0.0, (float) $entries['2026-10-06']->actual_hours, 0.001);
        $this->assertEqualsWithDelta(4.0, (float) $entries['2026-10-06']->hours, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $entries['2026-10-12']->actual_hours, 0.001);
        $this->assertEqualsWithDelta(4.0, (float) $entries['2026-10-14']->actual_hours, 0.001);
    }
}
