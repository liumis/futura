<?php

namespace Tests\Feature;

use App\Enums\EmployeeContractStatus;
use App\Filament\Admin\Resources\Employees\EmployeeResource;
use App\Filament\Admin\Resources\Employees\Pages\ListEmployees;
use App\Models\Employee;
use App\Models\EmployeeChild;
use App\Models\EmployeeContract;
use App\Models\User;
use App\Services\AnnualLeaveBalance;
use App\Services\AnnualLeaveCalculator;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeLeaveLeftTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_list_matches_the_accrued_calculator_and_shows_parent_days(): void
    {
        Carbon::setTestNow('2026-12-15');
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'contract_start_date' => '2025-03-03',
            'working_time_percentage' => 100,
        ]);
        EmployeeContract::query()->create([
            'employee_id' => $employee->getKey(),
            'status' => EmployeeContractStatus::Signed,
            'sign_date' => '2025-03-03',
            'effective_date_from' => '2025-03-03',
            'base_salary' => 2000,
        ]);
        EmployeeChild::query()->create([
            'employee_id' => $employee->getKey(),
            'birthdate' => '2020-01-15',
            'has_disability' => false,
        ]);

        $accrued = AnnualLeaveCalculator::calculate($employee, '2026-12-15');
        $fullYear = AnnualLeaveBalance::for($employee, '2026-12-15');

        $this->assertTrue($accrued['ok']);
        $this->assertNotSame(
            EmployeeResource::annualLeaveLabel($employee),
            $fullYear['remaining_days'].' d.',
        );

        Livewire::actingAs($admin)
            ->test(ListEmployees::class)
            ->assertSee('Leave left')
            ->assertSee('Parent days')
            ->assertSee(EmployeeResource::annualLeaveLabel($employee))
            ->assertSee(EmployeeResource::parentalLeaveLabel($employee))
            ->assertDontSee($fullYear['remaining_days'].' d.');
    }
}
