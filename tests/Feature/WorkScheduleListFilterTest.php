<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Admin\Resources\WorkSchedules\Pages\ListWorkSchedules;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkSchedule;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WorkScheduleListFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_filters_by_employee_and_month(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $deividas = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
        ]);
        $kristina = Employee::query()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
        ]);

        $december = WorkSchedule::query()->create([
            'employee_id' => $deividas->getKey(),
            'year' => 2026,
            'month' => 12,
        ]);
        $june = WorkSchedule::query()->create([
            'employee_id' => $deividas->getKey(),
            'year' => 2026,
            'month' => 6,
        ]);
        $kristinaDecember = WorkSchedule::query()->create([
            'employee_id' => $kristina->getKey(),
            'year' => 2026,
            'month' => 12,
        ]);

        Livewire::test(ListWorkSchedules::class)
            ->filterTable('employee_id', $deividas->getKey())
            ->assertCanSeeTableRecords([$december, $june])
            ->assertCanNotSeeTableRecords([$kristinaDecember])
            ->filterTable('period', '2026-12')
            ->assertCanSeeTableRecords([$december])
            ->assertCanNotSeeTableRecords([$june, $kristinaDecember]);
    }
}
