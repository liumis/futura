<?php

namespace Tests\Feature;

use App\Enums\EmployeeNpdType;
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

class ReportsSamGenerateTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-08-26 12:00:00'));
        Role::findOrCreate('admin');

        $this->admin = User::factory()->create([
            'email' => 'admin-sam@example.com',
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

    public function test_admin_can_open_sam_page_and_see_totals(): void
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
            'payment_date' => '2026-07-31',
            'gross_amount' => 1000,
            'sodra_employee_amount' => 195,
            'sodra_employer_amount' => 17.7,
            'gpm_amount' => 150,
            'status' => 'payed',
        ]);

        Livewire::test(ReportsSam::class)
            ->assertOk()
            ->assertSee('SAM report')
            ->assertSee('Generate PDF')
            ->set('data.month', '2026-08')
            ->assertSee('Jonas Testas')
            ->assertSee('2026-08-05')
            ->assertSee('212,70');
    }

    public function test_generate_without_sharepoint_notifies_failure(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ReportsSam::class)
            ->callAction('generateReport')
            ->assertNotified('Could not generate report');
    }
}
