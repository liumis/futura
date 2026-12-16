<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\AbsenceCalendar;
use App\Models\Employee;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AbsenceCalendarUrlTest extends TestCase
{
    use RefreshDatabase;

    public function test_month_view_employee_and_status_live_in_the_query_string(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-calendar-url@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
        ]);

        $component = Livewire::withQueryParams([
            'employee_id' => $employee->getKey(),
            'status' => 'confirmed',
            'month' => '2026-03',
            'view' => 'timeGridWeek',
        ])->test(AbsenceCalendar::class);

        $component
            ->assertSet('employeeId', $employee->getKey())
            ->assertSet('status', 'confirmed')
            ->assertSet('calendarMonth', '2026-03')
            ->assertSet('calendarView', 'timeGridWeek');

        $this->assertSame('2026-03-01', $component->instance()->calendarInitialDate());

        $component
            ->call('syncCalendarUrl', '2026-04', 'dayGridMonth')
            ->assertSet('calendarMonth', '2026-04')
            ->assertSet('calendarView', 'dayGridMonth');
    }

    public function test_url_for_employee_includes_month_when_date_provided(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-calendar-url-3@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $employee = Employee::query()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
        ]);

        $url = AbsenceCalendar::urlForEmployee($employee->getKey(), '2026-11-16');

        $this->assertStringContainsString('employee_id='.$employee->getKey(), $url);
        $this->assertStringContainsString('month=2026-11', $url);
    }

    public function test_invalid_month_and_view_fall_back_to_defaults(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-calendar-url-2@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::withQueryParams([
            'month' => 'not-a-month',
            'view' => 'agendaWeird',
        ])
            ->test(AbsenceCalendar::class)
            ->assertSet('calendarMonth', now()->format('Y-m'))
            ->assertSet('calendarView', 'dayGridMonth');
    }
}
