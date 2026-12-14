<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Admin\Resources\Employees\Pages\EditEmployee;
use App\Models\Employee;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EmployeeContractDatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_form_saves_start_end_and_signed_dates(): void
    {
        $admin = User::factory()->create(['email' => 'admin-contract-dates@example.com']);
        $admin->assignRole('admin');

        $employee = Employee::query()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(EditEmployee::class, ['record' => $employee->getKey()])
            ->assertSee('Contract start date')
            ->assertSee('End date')
            ->assertSee('Only for a fixed-term contract.')
            ->assertSee('Signed date')
            ->assertSee('Date the contract was signed.')
            ->fillForm([
                'contract_start_date' => '2026-01-15',
                'contract_end_date' => '2026-12-31',
                'contract_signed_date' => '2026-01-10',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $employee->refresh();
        $this->assertSame('2026-01-15', $employee->contract_start_date?->toDateString());
        $this->assertSame('2026-12-31', $employee->contract_end_date?->toDateString());
        $this->assertSame('2026-01-10', $employee->contract_signed_date?->toDateString());
    }
}
