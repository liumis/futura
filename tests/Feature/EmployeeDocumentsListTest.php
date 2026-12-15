<?php

namespace Tests\Feature;

use App\Enums\EmployeeContractStatus;
use App\Enums\EmployeeStatus;
use App\Enums\LeaveRequestStatus;
use App\Filament\Admin\Resources\Employees\Pages\ListEmployees;
use App\Filament\Admin\Support\EmployeeDocumentsList;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\EmployeeMonthlyPayment;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EmployeeDocumentsListTest extends TestCase
{
    use RefreshDatabase;

    public function test_documents_button_lists_every_file_tied_to_the_employee(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin);

        $type = DocumentType::query()->create(['name' => 'Prašymas']);
        $employee = Employee::query()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
        ]);
        $other = Employee::query()->create([
            'name' => 'Loreta',
            'surname' => 'Arman',
            'status' => EmployeeStatus::Active,
        ]);

        $salary = $this->document($type, 'Prašymas dėl darbo užmokesčio mokėjimo — Kristina Arman', '2026-05-20');
        $contractFile = $this->document($type, 'Darbo sutartis — Kristina Arman', '2026-05-20');
        $order = $this->document($type, 'Įsakymas dėl atostogų — Kristina Arman', '2026-08-06');
        $payslip = $this->document($type, 'Atsiskaitymo lapelis 2026-10 — Kristina Arman', '2026-10-31');
        $otherFile = $this->document($type, 'Prašymas priimti į darbą — Loreta Arman', '2025-02-28');

        $employee->requestDocuments()->attach($salary->getKey(), ['kind' => 'salary']);
        $other->requestDocuments()->attach($otherFile->getKey(), ['kind' => 'employment']);

        EmployeeContract::query()->create([
            'employee_id' => $employee->getKey(),
            'status' => EmployeeContractStatus::Signed,
            'sign_date' => '2026-05-20',
            'effective_date_from' => '2026-05-20',
            'base_salary' => 1500,
            'document_id' => $contractFile->getKey(),
        ]);

        $leaveType = LeaveRequestType::query()->create(['name' => 'Kasmetinės atostogos']);
        LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $leaveType->getKey(),
            'date_from' => '2026-08-07',
            'date_to' => '2026-08-14',
            'status' => LeaveRequestStatus::Confirmed,
            'order_document_id' => $order->getKey(),
        ]);

        EmployeeMonthlyPayment::query()->create([
            'employee_id' => $employee->getKey(),
            'payment_date' => '2026-10-31',
            'base_salary' => 1500,
            'gross_amount' => 1500,
            'npd_amount' => 0,
            'sodra_employee_amount' => 0,
            'sodra_employer_amount' => 0,
            'gpm_amount' => 0,
            'net_amount' => 1000,
            'status' => 'open',
            'payslip_document_id' => $payslip->getKey(),
        ]);

        $rows = EmployeeDocumentsList::rowsFor($employee);
        $names = array_column($rows, 'name');

        $this->assertSame([
            'Atsiskaitymo lapelis 2026-10 — Kristina Arman',
            'Įsakymas dėl atostogų — Kristina Arman',
            'Darbo sutartis — Kristina Arman',
            'Prašymas dėl darbo užmokesčio mokėjimo — Kristina Arman',
        ], $names);
        $this->assertNotContains('Prašymas priimti į darbą — Loreta Arman', $names);
        $this->assertSame(['Payslip', 'Leave order', 'Contract', 'Salary request'], array_column($rows, 'type_label'));

        Livewire::test(ListEmployees::class)
            ->assertTableActionVisible('documents', $employee);
    }

    private function document(DocumentType $type, string $name, string $date): Document
    {
        return Document::query()->create([
            'document_date' => $date,
            'name' => $name,
            'document_type_id' => $type->getKey(),
        ]);
    }
}
