<?php

namespace Tests\Feature;

use App\Enums\ActivityLogEvent;
use App\Enums\EmployeeContractStatus;
use App\Enums\EmployeeNpdType;
use App\Enums\LeaveRequestStatus;
use App\Filament\Admin\Resources\Employees\Pages\ManageEmployeePayslips;
use App\Models\ActivityLog;
use App\Models\CompanySetting;
use App\Models\Document;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\EmployeeMonthlyPayment;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\PayrollTaxSetting;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\WorkSchedule;
use App\Models\WorkScheduleEntry;
use App\Services\EmailTestMode;
use App\Services\EmployeePayslipDocumentGenerator;
use App\Services\EmployeePayslipPdfGenerator;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeePayslipsTest extends TestCase
{
    use RefreshDatabase;

    private Employee $employee;

    private EmployeeMonthlyPayment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        PayrollTaxSetting::forYear(2026);
        CompanySetting::query()->create([
            'company_name' => 'Futura Textiles Europe, UAB',
            'company_id' => '3067400042',
        ]);

        $this->employee = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'email' => 'deividas@example.com',
            'working_time_percentage' => 100,
            'npd_type' => EmployeeNpdType::Standard,
            'second_pillar_enrolled' => false,
        ]);

        $this->payment = EmployeeMonthlyPayment::query()->create([
            'employee_id' => $this->employee->getKey(),
            'payment_date' => '2026-10-31',
            'base_salary' => 4000,
            'gross_amount' => 3997.40,
            'npd_amount' => 0,
            'sodra_employee_amount' => 783.49,
            'sodra_employer_amount' => 69.95,
            'gpm_amount' => 795.48,
            'net_amount' => 2418.43,
            'status' => 'open',
        ]);

        $annual = LeaveRequestType::query()->firstOrCreate(['name' => 'Kasmetinės atostogos']);
        LeaveRequest::query()->create([
            'employee_id' => $this->employee->getKey(),
            'date_from' => '2026-10-12',
            'date_to' => '2026-10-14',
            'leave_request_type_id' => $annual->getKey(),
            'payment_gross' => 542.85,
            'status' => LeaveRequestStatus::Confirmed,
        ]);
    }

    public function test_lt_and_en_payslips_split_holiday_pay_from_salary(): void
    {
        $lt = EmployeePayslipPdfGenerator::build($this->payment, EmployeePayslipPdfGenerator::LANG_LT);
        $en = EmployeePayslipPdfGenerator::build($this->payment, EmployeePayslipPdfGenerator::LANG_EN);

        $this->assertSame('Atsiskaitymo lapelis', $lt['t']['title']);
        $this->assertSame('Payslip', $en['t']['title']);
        $this->assertSame('Darbo užmokestis', $lt['earnings'][0]['label']);
        $this->assertSame('Holiday pay', $en['earnings'][1]['label']);
        $this->assertEqualsWithDelta(3454.55, $lt['earnings'][0]['amount'], 0.001);
        $this->assertEqualsWithDelta(542.85, $lt['earnings'][1]['amount'], 0.001);
        $this->assertEqualsWithDelta(3997.40, $lt['earningsTotal'], 0.001);
        $this->assertStringNotContainsString(' / ', $en['periodLabel']);

        $both = EmployeePayslipPdfGenerator::build($this->payment);
        $this->assertSame('Atsiskaitymo lapelis / Payslip', $both['t']['title']);
        $this->assertSame('Darbo užmokestis / Salary', $both['earnings'][0]['label']);
        $this->assertStringContainsString(' / ', $both['periodLabel']);
    }

    public function test_create_stores_one_bilingual_document_and_drops_the_english_copy(): void
    {
        $type = EmployeePayslipDocumentGenerator::ensureDocumentTypeExists();
        $english = Document::query()->create([
            'document_date' => '2026-10-31',
            'name' => 'Payslip — Deividas Arman — 2026-10 (EN)',
            'document_type_id' => $type->getKey(),
            'flag_approved' => true,
        ]);
        $this->payment->forceFill(['payslip_en_document_id' => $english->getKey()])->save();

        $result = EmployeePayslipDocumentGenerator::createForPayment($this->payment->fresh(), email: false, allowLocalStorage: true);

        $this->payment->refresh();
        $this->assertSame($result['document']->getKey(), (int) $this->payment->payslip_document_id);
        $this->assertNull($this->payment->payslip_en_document_id);
        $this->assertNull(Document::withTrashed()->find($english->getKey()));
        $this->assertStringContainsString('Atsiskaitymo lapelis / Payslip', (string) $result['document']->name);
        $this->assertStringNotContainsString('(EN)', (string) $result['document']->name);
        Storage::disk('public')->assertExists((string) $result['document']->file_path);

        $generatedAt = $this->payment->fresh()?->payslip_generated_at;
        $this->assertNotNull($generatedAt);

        EmployeePayslipDocumentGenerator::createForPayment($this->payment->fresh(), email: false, allowLocalStorage: true);
        $again = $this->payment->fresh();
        $this->assertSame(1, $again?->payslipDocument()->count());
        $this->assertNull($again?->payslip_sent_at);
        $this->assertTrue($generatedAt->equalTo($again?->payslip_generated_at));

        $this->travel(1)->minutes();
        EmployeePayslipDocumentGenerator::createForPayment($again, email: false, allowLocalStorage: true, forceRegenerate: true);
        $this->assertTrue($this->payment->fresh()?->payslip_generated_at?->greaterThan($generatedAt));
    }

    public function test_send_to_custom_email_records_status_and_activity_log(): void
    {
        Mail::fake();
        EmployeePayslipDocumentGenerator::createForPayment($this->payment, email: false, allowLocalStorage: true);

        $result = EmployeePayslipDocumentGenerator::send($this->payment->fresh(), 'other@example.com');

        $this->assertTrue($result['sent']);
        $payment = $this->payment->fresh();
        $this->assertSame('sent', $payment?->payslip_send_status);
        $this->assertSame('other@example.com', $payment?->payslip_sent_to);
        $this->assertNotNull($payment?->payslip_sent_at);
        $this->assertSame('Sent', $payment?->payslipStatusLabel());

        $log = ActivityLog::query()->where('event_key', ActivityLogEvent::PayslipSent->value)->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('other@example.com', (string) $log->description);
    }

    public function test_send_blocked_by_email_test_mode_is_recorded(): void
    {
        SystemSetting::query()->updateOrCreate([], ['email_test_mode' => true]);
        EmailTestMode::clearCache();
        EmployeePayslipDocumentGenerator::createForPayment($this->payment, email: false, allowLocalStorage: true);

        $result = EmployeePayslipDocumentGenerator::send($this->payment->fresh());

        $this->assertFalse($result['sent']);
        $this->assertSame('blocked', $this->payment->fresh()?->payslip_send_status);
        $this->assertSame('deividas@example.com', $this->payment->fresh()?->payslip_sent_to);
        $this->assertTrue(ActivityLog::query()->where('event_key', ActivityLogEvent::PayslipSendFailed->value)->exists());
    }

    public function test_payslips_page_lists_months_and_sends_with_default_email(): void
    {
        Mail::fake();
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-payslips@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        EmployeePayslipDocumentGenerator::createForPayment($this->payment, email: false, allowLocalStorage: true);

        $period = EmployeePayslipDocumentGenerator::period($this->payment);
        $rendered = \App\Services\PayslipEmailTemplate::render($this->employee->fullName() ?: 'employee', $period);

        Livewire::test(ManageEmployeePayslips::class, ['record' => $this->employee->getKey()])
            ->assertOk()
            ->assertCanSeeTableRecords([$this->payment])
            ->assertSee('Download PDF')
            ->assertSee('Not sent')
            ->mountTableAction('sendPayslip', $this->payment)
            ->assertTableActionDataSet([
                'email' => 'deividas@example.com',
                'subject' => $rendered['subject'],
                'body' => $rendered['body'],
            ])
            ->setTableActionData([
                'email' => 'deividas@example.com',
                'subject' => 'Custom payslip subject',
                'body' => 'Custom payslip body',
            ])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $payment = $this->payment->fresh();
        $this->assertSame('sent', $payment?->payslip_send_status);
        $this->assertSame((int) $admin->getKey(), (int) $payment?->payslip_sent_by);
    }

    public function test_new_payment_uses_working_days_and_confirmed_leave(): void
    {
        Role::findOrCreate('admin');
        $admin = User::factory()->create(['email' => 'admin-new-payment@example.com']);
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        EmployeeContract::query()->create([
            'employee_id' => $this->employee->getKey(),
            'sign_date' => '2026-01-01',
            'effective_date_from' => '2026-01-01',
            'base_salary' => 1600,
            'status' => EmployeeContractStatus::Signed,
        ]);
        $schedule = WorkSchedule::query()->create([
            'employee_id' => $this->employee->getKey(),
            'year' => 2026,
            'month' => 12,
        ]);
        WorkScheduleEntry::query()->create([
            'work_schedule_id' => $schedule->getKey(),
            'work_date' => '2026-12-01',
            'hours' => 8,
            'actual_hours' => 8,
            'is_not_working_day' => false,
        ]);
        WorkScheduleEntry::query()->create([
            'work_schedule_id' => $schedule->getKey(),
            'work_date' => '2026-12-02',
            'hours' => 8,
            'actual_hours' => 0,
            'is_not_working_day' => false,
        ]);
        $annual = LeaveRequestType::query()->firstOrCreate(['name' => 'Kasmetinės atostogos']);
        LeaveRequest::query()->create([
            'employee_id' => $this->employee->getKey(),
            'date_from' => '2026-12-02',
            'date_to' => '2026-12-02',
            'leave_request_type_id' => $annual->getKey(),
            'payment_gross' => 50,
            'status' => LeaveRequestStatus::Confirmed,
        ]);

        Livewire::test(ManageEmployeePayslips::class, ['record' => $this->employee->getKey()])
            ->mountAction('newPayment')
            ->fillForm(['month' => '2026-12'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $created = EmployeeMonthlyPayment::query()
            ->where('employee_id', $this->employee->getKey())
            ->whereDate('payment_date', '2026-12-31')
            ->first();

        $this->assertNotNull($created);
        $this->assertEqualsWithDelta(850.0, (float) $created->base_salary, 0.001);
        $this->assertEqualsWithDelta(850.0, (float) $created->gross_amount, 0.001);
        $this->assertStringContainsString('1/2 working days', (string) $created->comment);
        $this->assertSame(4000.0, (float) $this->payment->fresh()?->base_salary);
    }
}
