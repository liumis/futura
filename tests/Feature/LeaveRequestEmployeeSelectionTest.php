<?php

namespace Tests\Feature;

use App\Enums\EmployeeStatus;
use App\Enums\LeaveRequestStatus;
use App\Filament\Admin\Resources\LeaveRequests\Pages\CreateLeaveRequest;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use App\Support\LeaveRequestEmployeeSelection;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LeaveRequestEmployeeSelectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_staff_defaults_to_self_and_cannot_select_others(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('manager', 'web');
        Role::findOrCreate('accountant', 'web');

        $staff = User::factory()->create(['email' => 'staff-leave@example.com']);
        $staff->assignRole('admin');

        $own = Employee::query()->create([
            'name' => 'Staff',
            'surname' => 'One',
            'user_id' => $staff->getKey(),
            'status' => EmployeeStatus::Active,
        ]);
        $other = Employee::query()->create([
            'name' => 'Other',
            'surname' => 'Two',
            'status' => EmployeeStatus::Active,
        ]);

        $this->assertFalse(LeaveRequestEmployeeSelection::canSelectForOthers($staff));
        $this->assertSame((int) $own->getKey(), LeaveRequestEmployeeSelection::currentEmployeeId($staff));
        $this->assertSame(
            (int) $own->getKey(),
            LeaveRequestEmployeeSelection::resolveEmployeeIdForSave($other->getKey(), $staff),
        );

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($staff);

        $type = LeaveRequestType::query()->create(['name' => 'Kasmetinės']);

        Livewire::test(CreateLeaveRequest::class)
            ->assertFormSet([
                'employee_id' => $own->getKey(),
            ])
            ->assertFormFieldIsHidden('employee_id')
            ->assertFormFieldIsHidden('show_inactive_employees')
            ->assertFormFieldIsHidden('payment_gross')
            ->fillForm([
                'leave_request_type_id' => $type->getKey(),
                'date_from' => '2026-12-20',
                'date_to' => '2026-12-22',
                'confirmed_by' => $staff->getKey(),
                'employee_id' => $other->getKey(),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $leave = LeaveRequest::query()->latest('id')->first();
        $this->assertNotNull($leave);
        $this->assertSame((int) $own->getKey(), (int) $leave->employee_id);
        $this->assertFalse($leave->extraApprovers()->where('users.id', $staff->getKey())->exists());
    }

    public function test_manager_hides_inactive_unless_checked_and_requires_subject_approval(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('manager', 'web');

        $manager = User::factory()->create(['email' => 'manager-leave@example.com']);
        $manager->assignRole(['admin', 'manager']);

        $subjectUser = User::factory()->create(['email' => 'subject-leave@example.com']);
        $subjectUser->assignRole('admin');

        $managerEmployee = Employee::query()->create([
            'name' => 'Manager',
            'surname' => 'Boss',
            'user_id' => $manager->getKey(),
            'status' => EmployeeStatus::Active,
        ]);
        $subject = Employee::query()->create([
            'name' => 'Subject',
            'surname' => 'Worker',
            'user_id' => $subjectUser->getKey(),
            'status' => EmployeeStatus::Active,
        ]);
        $inactive = Employee::query()->create([
            'name' => 'Gone',
            'surname' => 'Away',
            'status' => EmployeeStatus::Inactive,
        ]);

        $this->assertTrue(LeaveRequestEmployeeSelection::canSelectForOthers($manager));
        $this->assertTrue(LeaveRequestEmployeeSelection::shouldRequireSubjectApproval($manager));

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($manager);

        $type = LeaveRequestType::query()->create(['name' => 'Kasmetinės']);

        $page = Livewire::test(CreateLeaveRequest::class)
            ->assertFormFieldIsVisible('employee_id')
            ->assertFormFieldIsVisible('show_inactive_employees')
            ->assertFormFieldIsVisible('payment_gross')
            ->assertFormSet([
                'employee_id' => $managerEmployee->getKey(),
            ]);

        $html = $page->html();
        $this->assertStringContainsString('Subject Worker', $html);
        $this->assertStringNotContainsString('Gone Away', $html);

        $page->fillForm(['show_inactive_employees' => true]);
        $this->assertStringContainsString('Gone Away', $page->html());

        $page
            ->fillForm([
                'employee_id' => $subject->getKey(),
                'leave_request_type_id' => $type->getKey(),
                'date_from' => '2026-12-20',
                'date_to' => '2026-12-22',
                'confirmed_by' => $manager->getKey(),
                'show_inactive_employees' => false,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $leave = LeaveRequest::query()->latest('id')->first();
        $this->assertNotNull($leave);
        $this->assertSame((int) $subject->getKey(), (int) $leave->employee_id);
        $this->assertTrue(
            $leave->extraApprovers()->where('users.id', $subjectUser->getKey())->exists(),
        );
        $this->assertSame(LeaveRequestStatus::New, $leave->status);
    }

    public function test_accountant_can_select_others_without_forcing_subject_approval(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('accountant', 'web');

        $accountant = User::factory()->create(['email' => 'accountant-leave@example.com']);
        $accountant->assignRole(['admin', 'accountant']);

        $subjectUser = User::factory()->create(['email' => 'acct-subject@example.com']);
        $subjectUser->assignRole('admin');

        Employee::query()->create([
            'name' => 'Books',
            'surname' => 'Keeper',
            'user_id' => $accountant->getKey(),
            'status' => EmployeeStatus::Active,
        ]);
        $subject = Employee::query()->create([
            'name' => 'Paid',
            'surname' => 'Worker',
            'user_id' => $subjectUser->getKey(),
            'status' => EmployeeStatus::Active,
        ]);

        $this->assertTrue(LeaveRequestEmployeeSelection::canSelectForOthers($accountant));
        $this->assertFalse(LeaveRequestEmployeeSelection::shouldRequireSubjectApproval($accountant));

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($accountant);

        $type = LeaveRequestType::query()->create(['name' => 'Kasmetinės']);

        Livewire::test(CreateLeaveRequest::class)
            ->fillForm([
                'employee_id' => $subject->getKey(),
                'leave_request_type_id' => $type->getKey(),
                'date_from' => '2026-12-20',
                'date_to' => '2026-12-22',
                'confirmed_by' => $accountant->getKey(),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $leave = LeaveRequest::query()->latest('id')->first();
        $this->assertNotNull($leave);
        $this->assertSame((int) $subject->getKey(), (int) $leave->employee_id);
        $this->assertFalse(
            $leave->extraApprovers()->where('users.id', $subjectUser->getKey())->exists(),
        );
    }
}
