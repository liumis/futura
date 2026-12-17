<?php

namespace Tests\Feature;

use App\Enums\LeavePaymentTiming;
use App\Filament\Admin\Resources\LeaveRequests\Pages\CreateLeaveRequest;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use App\Enums\LeavePaymentTiming as Timing;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LeaveRequestPaymentTimingTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_form_saves_leave_pay_timing_and_pdf_includes_it(): void
    {
        Role::findOrCreate('admin', 'web');
        Role::findOrCreate('manager', 'web');

        $manager = User::factory()->create(['email' => 'leave-pay-timing@example.com']);
        $manager->assignRole(['admin', 'manager']);

        $employee = Employee::query()->create([
            'name' => 'Jonas',
            'surname' => 'Jonaitis',
            'user_id' => $manager->getKey(),
        ]);
        $type = LeaveRequestType::query()->create(['name' => 'Kasmetinės atostogos']);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($manager);

        Livewire::test(CreateLeaveRequest::class)
            ->assertFormSet([
                'payment_timing' => LeavePaymentTiming::BeforeLeave->value,
            ])
            ->fillForm([
                'employee_id' => $employee->getKey(),
                'leave_request_type_id' => $type->getKey(),
                'date_from' => '2026-12-28',
                'date_to' => '2026-12-29',
                'confirmed_by' => $manager->getKey(),
                'payment_timing' => LeavePaymentTiming::WithSalary->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $leave = LeaveRequest::query()->latest('id')->first();
        $this->assertNotNull($leave);
        $this->assertSame(LeavePaymentTiming::WithSalary, $leave->payment_timing);

        $html = view('pdf.leave-request-prasymas', [
            'leaveRequestId' => $leave->getKey(),
            'employeeName' => 'Jonas Jonaitis',
            'employeePosition' => null,
            'leaveTypeName' => 'Kasmetinės atostogos',
            'dateFrom' => '2026-12-28',
            'dateTo' => '2026-12-29',
            'comment' => '',
            'paymentTimingLabel' => 'Su darbo užmokesčiu / With salary',
            'paymentTimingSentenceLt' => Timing::WithSalary->requestSentenceLt(),
            'paymentTimingSentenceEn' => Timing::WithSalary->requestSentenceEn(),
            'companyName' => 'Test Co',
            'companyAddress' => null,
            'companyId' => null,
            'generatedAt' => '2026-12-17',
            't' => [
                'company_code' => 'Company code',
                'footer' => 'Generated',
            ],
        ])->render();

        $this->assertStringContainsString('Atostoginius prašau išmokėti kartu su darbo užmokesčiu.', $html);
        $this->assertStringContainsString('together with salary', $html);
    }
}
