<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Admin\Resources\Employees\Pages\ListEmployees;
use App\Models\Employee;
use App\Models\User;
use App\Services\EmployeePayslipDocumentGenerator;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeInlineEmailEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_personal_and_company_email_are_edited_inline(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-inline-email@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $employee = Employee::query()->create([
            'name' => 'Žaneta',
            'surname' => 'Jocienė',
            'email' => 'zaneta@futuratextiles.eu',
            'status' => EmployeeStatus::Active,
        ]);

        Livewire::test(ListEmployees::class)
            ->assertOk()
            ->assertSee('Email')
            ->assertSee('Personal')
            ->assertSee('Company')
            ->assertDontSeeHtml('fi-clickable')
            ->call('updateEmployeeEmail', $employee->getKey(), 'company_email', ' zaneta@futuratextiles.eu ')
            ->call('updateEmployeeEmail', $employee->getKey(), 'email', 'zaneta.personal@example.com')
            ->call('updateEmployeeEmail', $employee->getKey(), 'email', 'not-an-email')
            ->call('updateEmployeeEmail', $employee->getKey(), 'surname', 'Hacked');

        $employee->refresh();
        $this->assertSame('zaneta@futuratextiles.eu', $employee->company_email);
        $this->assertSame('zaneta.personal@example.com', $employee->email);
        $this->assertSame('Jocienė', $employee->surname);

        $employee->forceFill(['email' => null])->save();
        $this->assertSame('zaneta@futuratextiles.eu', EmployeePayslipDocumentGenerator::defaultRecipient($employee));
    }
}
