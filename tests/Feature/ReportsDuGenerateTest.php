<?php

namespace Tests\Feature;

use App\Enums\EmployeeNpdType;
use App\Filament\Admin\Pages\EmployeeReports;
use App\Filament\Admin\Pages\ReportsDu;
use App\Filament\Admin\Pages\ReportsGpm312;
use App\Filament\Admin\Pages\ReportsGpm313;
use App\Filament\Admin\Pages\ReportsSam;
use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\EmployeeMonthlyPayment;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ReportsDuGenerateTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));
        Role::findOrCreate('admin');

        $this->admin = User::factory()->create([
            'email' => 'admin-du-report@example.com',
        ]);
        $this->admin->assignRole('admin');

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        CompanySetting::query()->create([
            'company_name' => 'UAB FUTURA TEXTILES EUROPE',
            'company_id' => '306740042',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_payroll_reports_live_under_employees_and_contracts(): void
    {
        $this->assertSame('Employees & contracts', ReportsDu::getNavigationGroup());
        $this->assertSame('Reports', ReportsDu::getNavigationParentItem());
        $this->assertSame('Employees & contracts', ReportsGpm313::getNavigationGroup());
        $this->assertSame('Reports', ReportsGpm313::getNavigationParentItem());
        $this->assertSame('Employees & contracts', ReportsSam::getNavigationGroup());
        $this->assertSame('Reports', ReportsSam::getNavigationParentItem());
        $this->assertSame('Employees & contracts', ReportsGpm312::getNavigationGroup());
        $this->assertSame('Reports', ReportsGpm312::getNavigationParentItem());
        $this->assertSame('Reports', EmployeeReports::getNavigationLabel());
    }

    public function test_admin_can_open_du_report_and_filter_by_employee(): void
    {
        $this->actingAs($this->admin);

        $deividas = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'working_time_percentage' => 100,
            'npd_type' => EmployeeNpdType::Standard,
        ]);
        $kristina = Employee::query()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
            'working_time_percentage' => 25,
            'npd_type' => EmployeeNpdType::Standard,
        ]);

        $deividasPayment = EmployeeMonthlyPayment::query()->create([
            'employee_id' => $deividas->getKey(),
            'payment_date' => '2026-11-30',
            'base_salary' => 3400,
            'gross_amount' => 3942.73,
            'net_amount' => 2385.35,
            'gpm_amount' => 788.55,
            'sodra_employee_amount' => 768.83,
            'sodra_employer_amount' => 98.17,
            'status' => 'payed',
        ]);
        $kristinaPayment = EmployeeMonthlyPayment::query()->create([
            'employee_id' => $kristina->getKey(),
            'payment_date' => '2026-11-30',
            'base_salary' => 421.60,
            'gross_amount' => 490.15,
            'net_amount' => 296.54,
            'gpm_amount' => 98.03,
            'sodra_employee_amount' => 95.58,
            'sodra_employer_amount' => 8.68,
            'status' => 'payed',
        ]);

        Livewire::test(ReportsDu::class)
            ->assertOk()
            ->assertSee('DU report')
            ->assertSee('Generate PDF')
            ->set('data.month', '2026-11')
            ->assertCanSeeTableRecords([$deividasPayment, $kristinaPayment])
            ->set('data.employee_id', $deividas->getKey())
            ->assertCanSeeTableRecords([$deividasPayment])
            ->assertCanNotSeeTableRecords([$kristinaPayment]);
    }

    public function test_generate_without_sharepoint_notifies_failure(): void
    {
        $this->actingAs($this->admin);

        $employee = Employee::query()->create([
            'name' => 'Jonas',
            'surname' => 'Testas',
            'working_time_percentage' => 100,
            'npd_type' => EmployeeNpdType::Standard,
        ]);

        EmployeeMonthlyPayment::query()->create([
            'employee_id' => $employee->getKey(),
            'payment_date' => '2026-11-30',
            'gross_amount' => 1000,
            'status' => 'payed',
        ]);

        Livewire::test(ReportsDu::class)
            ->set('data.month', '2026-11')
            ->callAction('generateReport')
            ->assertNotified('Could not generate report');
    }
}
