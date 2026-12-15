<?php

namespace Tests\Unit;

use App\Filament\Admin\Resources\LeaveRequests\Pages\ListLeaveRequests;
use App\Filament\Admin\Support\ConfirmationTooltip;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ConfirmationTooltipTest extends TestCase
{
    use RefreshDatabase;

    public function test_tooltip_names_the_confirmer_and_the_time(): void
    {
        $user = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'deividas-confirm@example.com',
        ]);

        $this->assertSame(
            'Confirmed 2026-12-15 09:30 by Deividas Arman',
            ConfirmationTooltip::text($user, '2026-12-15 09:30:00'),
        );
        $this->assertNull(ConfirmationTooltip::text(null, null));
    }

    public function test_leave_status_badge_exposes_the_confirmation_tooltip(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create([
            'name' => 'Liudas',
            'surname' => 'Markevičius',
            'email' => 'admin-leave-tooltip@example.com',
        ]);
        $admin->assignRole('admin');

        $employee = Employee::query()->create([
            'name' => 'Žaneta',
            'surname' => 'Jocienė',
        ]);
        $type = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);
        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => '2026-08-10',
            'date_to' => '2026-08-13',
            'status' => 'confirmed',
            'confirmed_by' => $admin->getKey(),
            'confirmed_at' => '2026-08-01 11:05:00',
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ListLeaveRequests::class)
            ->assertOk()
            ->assertSee('Confirmed 2026-08-01 11:05 by Liudas');
    }
}
