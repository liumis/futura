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
                'payment_timing' => LeavePaymentTiming::WithSalary->value,
            ])
            ->fillForm([
                'employee_id' => $employee->getKey(),
                'leave_request_type_id' => $type->getKey(),
                'date_from' => '2026-12-28',
                'date_to' => '2026-12-29',
                'confirmed_by' => $manager->getKey(),
            ])
            ->assertFormSet([
                'payment_timing' => LeavePaymentTiming::WithSalary->value,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $leave = LeaveRequest::query()->latest('id')->first();
        $this->assertNotNull($leave);
        $this->assertSame(LeavePaymentTiming::WithSalary, $leave->payment_timing);

        $html = view('pdf.leave-request-prasymas', [
            'employeeName' => 'Jonas Jonaitis',
            'employeePosition' => 'Specialistas / Specialist',
            'companyName' => 'Test Co',
            'addresseeLt' => 'Direktoriui',
            'addresseeEn' => 'To the Director',
            'titleLt' => 'DĖL KASMETINIŲ ATOSTOGŲ',
            'titleEn' => 'FOR ANNUAL LEAVE',
            'documentDate' => '2026.12.17',
            'bodyLt' => 'Prašau suteikti man kasmetines atostogas 2 (dvi) darbo dienas, nuo 2026 m. gruodžio 28 d. iki 2026 m. gruodžio 29 d. imtinai.',
            'bodyEn' => 'Please grant me annual leave for 2 (two) working days, from 28 December 2026 to 29 December 2026 inclusive.',
            'showPayment' => true,
            'paymentLt' => Timing::WithSalary->requestSentenceLt('gruodžio'),
            'paymentEn' => Timing::WithSalary->requestSentenceEn('December'),
            'comment' => '',
        ])->render();

        $this->assertStringContainsString('Jonas Jonaitis', $html);
        $this->assertStringContainsString('Specialistas / Specialist', $html);
        $this->assertStringContainsString('PRAŠYMAS / REQUEST', $html);
        $this->assertStringContainsString('DĖL KASMETINIŲ ATOSTOGŲ', $html);
        $this->assertStringContainsString('FOR ANNUAL LEAVE', $html);
        $this->assertStringContainsString('Atostoginius, prašau išmokėti kartu su gruodžio mėn. atlyginimu.', $html);
        $this->assertStringContainsString('together with the December salary', $html);
        $this->assertStringContainsString('(parašas / signature)', $html);
        $this->assertStringNotContainsString('Sugeneruota sistemoje', $html);
        $this->assertStringNotContainsString('Generated in system', $html);

        $ltBodyPos = strpos($html, 'Prašau suteikti man kasmetines atostogas');
        $enBodyPos = strpos($html, 'Please grant me annual leave');
        $ltPayPos = strpos($html, 'Atostoginius, prašau išmokėti');
        $enPayPos = strpos($html, 'together with the December salary');
        $this->assertNotFalse($ltBodyPos);
        $this->assertNotFalse($enBodyPos);
        $this->assertNotFalse($ltPayPos);
        $this->assertNotFalse($enPayPos);
        $this->assertLessThan($enBodyPos, $ltBodyPos);
        $this->assertLessThan($ltPayPos, $enBodyPos);
        $this->assertLessThan($enPayPos, $ltPayPos);
    }

    public function test_leave_pay_timing_does_not_apply_to_sick_leave(): void
    {
        $sick = LeaveRequestType::query()->create([
            'name' => 'Nedarbingumas ligoniui slaugyti',
            'timesheet_code' => 'L',
        ]);
        $annual = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);

        $this->assertFalse(LeaveRequest::typeUsesLeavePayTiming($sick->getKey()));
        $this->assertTrue(LeaveRequest::typeUsesLeavePayTiming($annual->getKey()));
    }
}
