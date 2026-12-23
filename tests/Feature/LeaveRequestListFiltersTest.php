<?php

namespace Tests\Feature;

use App\Enums\LeaveRequestStatus;
use App\Filament\Admin\Resources\LeaveRequests\Pages\ListLeaveRequests;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LeaveRequestListFiltersTest extends TestCase
{
    use RefreshDatabase;

    public function test_from_and_to_filters_limit_the_leave_request_list(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['email' => 'admin-leave-filters@example.com']);
        $admin->assignRole('admin');

        $employee = Employee::query()->create([
            'name' => 'Zaneta',
            'surname' => 'Jociene',
        ]);
        $type = LeaveRequestType::query()->create(['name' => 'Kasmetinės atostogos']);

        $inside = LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => '2026-12-21',
            'date_to' => '2026-12-23',
            'status' => LeaveRequestStatus::New,
        ]);
        $outside = LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => '2026-11-02',
            'date_to' => '2026-11-04',
            'status' => LeaveRequestStatus::New,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ListLeaveRequests::class)
            ->assertCanSeeTableRecords([$inside, $outside])
            ->filterTable('from', ['from' => '2026-12-01'])
            ->filterTable('until', ['until' => '2026-12-31'])
            ->assertCanSeeTableRecords([$inside])
            ->assertCanNotSeeTableRecords([$outside]);
    }

    public function test_leave_request_list_shows_the_absence_type(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create(['email' => 'admin-leave-type@example.com']);
        $admin->assignRole('admin');

        $employee = Employee::query()->create([
            'name' => 'Zaneta',
            'surname' => 'Jociene',
        ]);
        $annual = LeaveRequestType::query()->create(['name' => 'Kasmetinės atostogos']);
        $parental = LeaveRequestType::query()->create(['name' => 'Tėvadienis / Mamadienis']);
        $sick = LeaveRequestType::query()->create(['name' => 'Nedarbingumas']);

        foreach ([$annual, $parental, $sick] as $index => $type) {
            LeaveRequest::query()->create([
                'employee_id' => $employee->getKey(),
                'leave_request_type_id' => $type->getKey(),
                'date_from' => '2026-12-0'.($index + 1),
                'date_to' => '2026-12-0'.($index + 1),
                'status' => LeaveRequestStatus::Confirmed,
            ]);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        Livewire::test(ListLeaveRequests::class)
            ->assertSee('Type')
            ->assertSee('Kasmetinės atostogos')
            ->assertSee('Tėvadienis / Mamadienis')
            ->assertSee('Nedarbingumas');
    }
}
