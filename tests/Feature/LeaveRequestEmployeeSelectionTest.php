<?php

namespace Tests\Feature;

use App\Enums\AdminModule;
use App\Enums\EmployeeStatus;
use App\Enums\LeavePaymentTiming;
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

    public function test_create_defaults_confirmed_by_to_general_manager(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('manager', 'web');
        Role::findOrCreate('employee', 'web');

        $staff = User::factory()->create(['email' => 'staff-default-confirmer@example.com']);
        $staff->assignRole(['admin', 'employee']);
        $managerUser = User::factory()->create([
            'name' => 'Liudas',
            'surname' => 'Markevičius',
            'email' => 'gm-leave@example.com',
        ]);
        $managerUser->assignRole(['admin', 'manager']);

        Employee::query()->create([
            'name' => 'Staff',
            'surname' => 'One',
            'user_id' => $staff->getKey(),
            'status' => EmployeeStatus::Active,
        ]);
        Employee::query()->create([
            'name' => 'Liudas',
            'surname' => 'Markevičius',
            'user_id' => $managerUser->getKey(),
            'status' => EmployeeStatus::Active,
            'is_general_manager' => true,
        ]);

        $this->assertSame(
            (int) $managerUser->getKey(),
            LeaveRequestEmployeeSelection::defaultConfirmerUserId(),
        );

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($staff);

        Livewire::test(CreateLeaveRequest::class)
            ->assertFormFieldIsVisible('confirmed_by')
            ->assertFormSet([
                'confirmed_by' => $managerUser->getKey(),
            ]);
    }

    public function test_confirmed_by_hidden_for_regular_employee_but_still_defaults_to_manager(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('manager', 'web');
        Role::findOrCreate('employee', 'web');

        $employeeUser = User::factory()->create(['email' => 'employee-confirmer-hidden@example.com']);
        $employeeUser->assignRole('employee');
        $managerUser = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'gm-hidden-confirmer@example.com',
        ]);
        $managerUser->assignRole(['admin', 'manager']);

        Employee::query()->create([
            'name' => 'Worker',
            'surname' => 'One',
            'user_id' => $employeeUser->getKey(),
            'status' => EmployeeStatus::Active,
        ]);
        Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'user_id' => $managerUser->getKey(),
            'status' => EmployeeStatus::Active,
            'is_general_manager' => true,
        ]);

        $this->assertFalse(LeaveRequestEmployeeSelection::canChooseConfirmer($employeeUser));
        $this->assertTrue(LeaveRequestEmployeeSelection::canChooseConfirmer($managerUser));
        $this->assertSame(
            (int) $managerUser->getKey(),
            LeaveRequestEmployeeSelection::resolveConfirmerUserId(null, $employeeUser),
        );
        $this->assertSame(
            (int) $managerUser->getKey(),
            LeaveRequestEmployeeSelection::resolveConfirmerUserId($employeeUser->getKey(), $employeeUser),
        );
    }

    public function test_admin_manager_and_accountant_can_select_others(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('manager', 'web');
        Role::findOrCreate('accountant', 'web');
        Role::findOrCreate('employee', 'web');

        $admin = User::factory()->create(['email' => 'admin-select-others@example.com']);
        $admin->assignRole('admin');
        $manager = User::factory()->create(['email' => 'manager-select-others@example.com']);
        $manager->assignRole('manager');
        $accountant = User::factory()->create(['email' => 'accountant-select-others@example.com']);
        $accountant->assignRole('accountant');
        $employee = User::factory()->create(['email' => 'employee-no-select-others@example.com']);
        $employee->assignRole('employee');

        $this->assertTrue(LeaveRequestEmployeeSelection::canSelectForOthers($admin));
        $this->assertTrue(LeaveRequestEmployeeSelection::canSelectForOthers($manager));
        $this->assertTrue(LeaveRequestEmployeeSelection::canSelectForOthers($accountant));
        $this->assertFalse(LeaveRequestEmployeeSelection::canSelectForOthers($employee));
    }

    public function test_regular_staff_defaults_to_self_and_cannot_select_others(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('manager', 'web');
        Role::findOrCreate('accountant', 'web');
        Role::findOrCreate('project manager', 'web');

        // Project managers with Employees module can open leave requests, but not for others.
        $staff = User::factory()->create([
            'email' => 'staff-leave@example.com',
            'modules' => [AdminModule::EmployeesContracts->value],
        ]);
        $staff->assignRole('project manager');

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

        $type = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);

        Livewire::test(CreateLeaveRequest::class)
            ->assertFormSet([
                'employee_id' => $own->getKey(),
            ])
            ->assertFormFieldIsHidden('employee_id')
            ->assertFormFieldIsHidden('show_inactive_employees')
            ->fillForm([
                'leave_request_type_id' => $type->getKey(),
                'date_from' => '2026-12-20',
                'date_to' => '2026-12-22',
                'confirmed_by' => $staff->getKey(),
                'employee_id' => $other->getKey(),
                'payment_timing' => LeavePaymentTiming::WithSalary->value,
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

        $type = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);

        $page = Livewire::test(CreateLeaveRequest::class)
            ->assertFormFieldIsVisible('employee_id')
            ->assertFormFieldIsVisible('show_inactive_employees')
            ->assertFormFieldIsVisible('confirmed_by')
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
                'payment_timing' => LeavePaymentTiming::WithSalary->value,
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

    public function test_confirmer_options_include_accountant_manager_and_admin(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('manager', 'web');
        Role::findOrCreate('accountant', 'web');
        Role::findOrCreate('employee', 'web');

        $admin = User::factory()->create([
            'name' => 'Admin',
            'surname' => 'One',
            'email' => 'confirmer-admin@example.com',
        ]);
        $admin->assignRole('admin');

        $manager = User::factory()->create([
            'name' => 'Manager',
            'surname' => 'Two',
            'email' => 'confirmer-manager@example.com',
        ]);
        $manager->assignRole('manager');

        $accountant = User::factory()->create([
            'name' => 'Accountant',
            'surname' => 'Three',
            'email' => 'confirmer-accountant@example.com',
        ]);
        $accountant->assignRole('accountant');

        $employee = User::factory()->create([
            'name' => 'Employee',
            'surname' => 'Four',
            'email' => 'confirmer-employee@example.com',
        ]);
        $employee->assignRole('employee');

        $options = LeaveRequestEmployeeSelection::confirmerOptions();

        $this->assertArrayHasKey($admin->getKey(), $options);
        $this->assertArrayHasKey($manager->getKey(), $options);
        $this->assertArrayHasKey($accountant->getKey(), $options);
        $this->assertArrayNotHasKey($employee->getKey(), $options);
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

        $type = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);

        Livewire::test(CreateLeaveRequest::class)
            ->assertFormFieldIsVisible('confirmed_by')
            ->fillForm([
                'employee_id' => $subject->getKey(),
                'leave_request_type_id' => $type->getKey(),
                'date_from' => '2026-12-20',
                'date_to' => '2026-12-22',
                'confirmed_by' => $accountant->getKey(),
                'payment_timing' => LeavePaymentTiming::WithSalary->value,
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
