<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Admin\Resources\Employees\Pages\ListEmployees;
use App\Models\Employee;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeListActiveFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_employees_list_defaults_to_active_only(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-emp-filter@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Employee::query()->create([
            'name' => 'Active',
            'surname' => 'Person',
            'status' => EmployeeStatus::Active,
        ]);
        Employee::query()->create([
            'name' => 'Archived',
            'surname' => 'Person',
            'status' => EmployeeStatus::Inactive,
        ]);

        Livewire::test(ListEmployees::class)
            ->assertOk()
            ->assertCanSeeTableRecords(
                Employee::query()->where('status', EmployeeStatus::Active)->get(),
            )
            ->assertCanNotSeeTableRecords(
                Employee::query()->where('status', EmployeeStatus::Inactive)->get(),
            );
    }

    public function test_show_archived_toggle_reveals_inactive_employees(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-emp-filter-2@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $active = Employee::query()->create([
            'name' => 'Active',
            'surname' => 'Person',
            'status' => EmployeeStatus::Active,
        ]);
        $archived = Employee::query()->create([
            'name' => 'Archived',
            'surname' => 'Person',
            'status' => EmployeeStatus::Inactive,
        ]);

        Livewire::test(ListEmployees::class)
            ->assertCanNotSeeTableRecords([$archived])
            ->set('tableFilters.show_archived.isActive', true)
            ->assertCanSeeTableRecords([$active, $archived]);
    }
}
