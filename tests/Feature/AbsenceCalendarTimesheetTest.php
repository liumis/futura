<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Filament\Admin\Pages\AbsenceCalendar;
use App\Models\Employee;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AbsenceCalendarTimesheetTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('admin');
        $this->admin = User::factory()->create(['email' => 'admin-timesheet@example.com']);
        $this->admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);
        Storage::fake('local');
    }

    public function test_select_all_active_excludes_archived_employees(): void
    {
        $active = Employee::query()->create([
            'name' => 'Active',
            'surname' => 'One',
            'status' => EmployeeStatus::Active,
        ]);
        Employee::query()->create([
            'name' => 'Archived',
            'surname' => 'Two',
            'status' => EmployeeStatus::Inactive,
        ]);

        $component = Livewire::test(AbsenceCalendar::class)
            ->call('mountAction', 'timesheetPdf')
            ->fillForm([
                'select_all' => true,
            ]);

        $ids = collect($component->get('mountedActions.0.data.employee_ids') ?? [])
            ->map(fn ($id): int => (int) $id)
            ->all();

        $this->assertSame([(int) $active->getKey()], $ids);
    }

    public function test_show_archived_includes_inactive_in_options(): void
    {
        Employee::query()->create([
            'name' => 'Active',
            'surname' => 'One',
            'status' => EmployeeStatus::Active,
        ]);
        Employee::query()->create([
            'name' => 'Archived',
            'surname' => 'Two',
            'status' => EmployeeStatus::Inactive,
        ]);

        $method = new ReflectionMethod(AbsenceCalendar::class, 'timesheetEmployeeOptions');
        $method->setAccessible(true);

        $hidden = $method->invoke(null, false);
        $shown = $method->invoke(null, true);

        $this->assertCount(1, $hidden);
        $this->assertCount(2, $shown);
        $this->assertTrue(collect($shown)->contains(
            fn (string $label): bool => str_contains($label, '(archived)'),
        ));
    }

    public function test_timesheet_preview_stores_pdf_and_opens_preview_action(): void
    {
        $employee = Employee::query()->create([
            'name' => 'Active',
            'surname' => 'One',
            'status' => EmployeeStatus::Active,
            'position' => 'Direktorius',
            'position_en' => 'Director',
        ]);

        $component = Livewire::test(AbsenceCalendar::class, ['employeeId' => $employee->getKey()])
            ->callAction('timesheetPdf', data: [
                'month' => now()->format('Y-m'),
                'show_archived' => false,
                'select_all' => false,
                'employee_ids' => [$employee->getKey()],
            ])
            ->assertActionMounted('previewTimesheetPdf');

        $path = $component->get('timesheetPreviewRelativePath');
        $this->assertNotNull($path);
        $this->assertTrue(Storage::disk('local')->exists((string) $path));
        $this->assertStringStartsWith('%PDF', (string) Storage::disk('local')->get((string) $path));

        $html = (string) $component->instance()->timesheetPreviewHtml();
        $this->assertStringContainsString('Monthly working time record sheet', $html);
        $this->assertStringContainsString('body { padding: 6mm; }', $html);
    }

    public function test_signed_timesheet_preview_route_serves_pdf(): void
    {
        Storage::disk('local')->put('tmp/timesheets/test-preview.pdf', '%PDF-1.4 test');

        $url = URL::temporarySignedRoute(
            'absence-calendar.timesheet-preview',
            now()->addMinutes(5),
            ['path' => 'tmp/timesheets/test-preview.pdf'],
        );

        $this->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
