<?php

namespace Tests\Unit;

use App\Enums\LeavePaymentTiming;
use App\Enums\LeaveRequestStatus;
use App\Models\CompanySetting;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use App\Services\AnnualLeaveBalance;
use App\Services\DocumentApprover;
use App\Services\LeaveRequestOrderPdfGenerator;
use App\Support\AnnualLeaveOrderText;
use App\Support\LeaveRequestPrasymasText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class AnnualLeaveOrderTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_annual_order_uses_the_director_order_wording(): void
    {
        CompanySetting::instance()->update([
            'company_name' => 'Futura Textiles Europe, UAB',
            'company_id' => '306740042',
            'company_address' => 'Ringuvos g. 30-2, LT-78415 Šiauliai',
        ]);

        Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'position' => 'Direktorius',
            'position_en' => 'Director',
            'is_general_manager' => true,
        ]);
        $kristina = Employee::query()->create([
            'name' => 'Kristina',
            'surname' => 'Arman',
            'position' => 'Vadybininkas',
            'position_en' => 'Manager',
        ]);
        $zaneta = Employee::query()->create([
            'name' => 'Žaneta',
            'surname' => 'Jocienė',
            'position' => 'Vyr Buhalterė',
            'position_en' => 'Chief accountant',
        ]);
        $type = LeaveRequestType::query()->create([
            'name' => AnnualLeaveBalance::TYPE_NAME,
            'timesheet_code' => 'A',
        ]);
        $orderType = DocumentType::query()->create(['name' => 'Įsakymas']);
        $requestType = DocumentType::query()->create(['name' => 'Prašymas']);
        $order = Document::query()->create([
            'document_date' => '2026-12-18',
            'name' => 'Įsakymas Nr. 13 — Dėl kasmetinių atostogų',
            'document_type_id' => $orderType->getKey(),
        ]);
        $manager = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
        ]);

        $kristinaLeave = $this->annualLeave($kristina, $type, $requestType, $order, $manager, '2026-12-21', '2026-12-31');
        $this->annualLeave($zaneta, $type, $requestType, $order, $manager, '2026-12-28', '2026-12-29');

        $text = AnnualLeaveOrderText::for($kristinaLeave->fresh(['employee', 'document', 'orderDocument', 'leaveRequestType']));
        $kristinaDays = AnnualLeaveBalance::countWorkingDays(Carbon::parse('2026-12-21'), Carbon::parse('2026-12-31'));
        $zanetaDays = AnnualLeaveBalance::countWorkingDays(Carbon::parse('2026-12-28'), Carbon::parse('2026-12-29'));

        $this->assertSame('13', $text['orderNumber']);
        $this->assertSame('2026 m. gruodžio mėn. 18 d. Nr. 13', $text['dateLineLt']);
        $this->assertSame('Šiauliai', $text['place']);
        $this->assertSame('DĖL KASMETINIŲ ATOSTOGŲ', $text['subjectLt']);
        $this->assertCount(2, $text['paragraphsLt']);
        $this->assertStringContainsString('vadybininkei Kristinai Arman', $text['paragraphsLt'][0]);
        $this->assertStringContainsString(LeaveRequestPrasymasText::workingDaysPhraseLt($kristinaDays), $text['paragraphsLt'][0]);
        $this->assertStringContainsString('2026 m. gruodžio mėn. 21 d.', $text['paragraphsLt'][0]);
        $this->assertStringContainsString('Kristinos Arman 2026 m. gruodžio mėn. 18 d. prašymą', $text['paragraphsLt'][0]);
        $this->assertStringContainsString('vyr. buhalterei Žanetai Jocienei', $text['paragraphsLt'][1]);
        $this->assertStringContainsString(LeaveRequestPrasymasText::workingDaysPhraseLt($zanetaDays), $text['paragraphsLt'][1]);
        $this->assertSame('Atostoginius išmokėti kartu su atlyginimu už gruodžio mėn.', $text['paymentLt']);
        $this->assertStringContainsString('December salary', $text['paymentEn']);

        $pdf = LeaveRequestOrderPdfGenerator::generate($kristinaLeave->fresh(['employee', 'document', 'orderDocument', 'leaveRequestType', 'confirmedBy']));
        $parsed = (new Parser)->parseContent($pdf)->getText();

        $this->assertStringContainsString('DIREKTORIAUS / DIRECTOR\'S', $parsed);
        $this->assertStringContainsString('ĮSAKYMAS / ORDER', $parsed);
        $this->assertStringContainsString('DĖL KASMETINIŲ ATOSTOGŲ', $parsed);
        $this->assertStringNotContainsString('Company code', $parsed);
        $this->assertStringNotContainsString('Įmonės kodas', $parsed);
        $this->assertStringContainsString('Atostoginius išmokėti kartu su atlyginimu už gruodžio mėn.', $parsed);
        $this->assertStringContainsString("Kristina Arman's request", $parsed);
        $this->assertStringContainsString('Direktorius', $parsed);
        $this->assertStringNotContainsString('Vadovaudamasis', $parsed);
        $this->assertStringNotContainsString('AT-', $parsed);

        $stamped = DocumentApprover::stampPdf($pdf, $manager);
        $stampedText = (new Parser)->parseContent($stamped)->getText();
        $this->assertStringContainsString('Patvirtinta', $stampedText);
        $this->assertStringContainsString('Approved', $stampedText);
        $this->assertStringNotContainsString('Dokumentą patvirtino', $stampedText);
        $this->assertStringNotContainsString('Document approved', $stampedText);
    }

    private function annualLeave(
        Employee $employee,
        LeaveRequestType $type,
        DocumentType $requestType,
        Document $order,
        User $manager,
        string $from,
        string $to,
    ): LeaveRequest {
        $request = Document::query()->create([
            'document_date' => '2026-12-18',
            'name' => 'Prašymas — Kasmetinės atostogos — '.$employee->fullName(),
            'document_type_id' => $requestType->getKey(),
        ]);

        return LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => $from,
            'date_to' => $to,
            'payment_timing' => LeavePaymentTiming::WithSalary,
            'status' => LeaveRequestStatus::Confirmed,
            'confirmed_by' => $manager->getKey(),
            'confirmed_at' => '2026-12-18 08:00:00',
            'document_id' => $request->getKey(),
            'order_document_id' => $order->getKey(),
        ]);
    }
}
