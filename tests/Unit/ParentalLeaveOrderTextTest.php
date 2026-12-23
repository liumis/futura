<?php

namespace Tests\Unit;

use App\Enums\LeaveRequestStatus;
use App\Models\CompanySetting;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Models\User;
use App\Services\DocumentApprover;
use App\Services\LeaveRequestOrderPdfGenerator;
use App\Services\ParentalLeaveCalculator;
use App\Support\LithuanianPersonName;
use App\Support\ParentalLeaveOrderText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class ParentalLeaveOrderTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_lithuanian_names_and_positions_use_order_cases(): void
    {
        $this->assertSame('Žanetai Jocienei', LithuanianPersonName::dative('Žaneta Jocienė'));
        $this->assertSame('Žanetos Jocienės', LithuanianPersonName::genitive('Žaneta Jocienė'));
        $this->assertSame('Kristinai Arman', LithuanianPersonName::dative('Kristina Arman'));
        $this->assertSame('Deividui Arman', LithuanianPersonName::dative('Deividas Arman'));
        $this->assertSame('vyr. buhalterei', LithuanianPersonName::positionDative('Vyr Buhalterė'));
        $this->assertSame('vadybininkei', LithuanianPersonName::positionDativeFor('Vadybininkas', 'Kristina Arman'));
        $this->assertSame('direktoriui', LithuanianPersonName::positionDativeFor('Direktorius', 'Deividas Arman'));
    }

    public function test_parental_order_uses_the_director_order_wording(): void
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
        $employee = Employee::query()->create([
            'name' => 'Žaneta',
            'surname' => 'Jocienė',
            'position' => 'Vyr Buhalterė',
            'position_en' => 'Chief accountant',
        ]);
        $type = LeaveRequestType::query()->create([
            'name' => ParentalLeaveCalculator::TYPE_NAME,
            'timesheet_code' => 'M',
        ]);
        $orderType = DocumentType::query()->create(['name' => 'Įsakymas']);
        $requestType = DocumentType::query()->create(['name' => 'Prašymas']);
        $request = Document::query()->create([
            'document_date' => '2026-12-18',
            'name' => 'Prašymas — Tėvadienis / Mamadienis — Žaneta Jocienė',
            'document_type_id' => $requestType->getKey(),
        ]);
        $order = Document::query()->create([
            'document_date' => '2026-12-18',
            'name' => 'Įsakymas Nr. 14 — Dėl papildomos poilsio dienos suteikimo',
            'document_type_id' => $orderType->getKey(),
        ]);
        $manager = User::factory()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
        ]);

        $leave = LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => '2026-12-31',
            'date_to' => '2026-12-31',
            'status' => LeaveRequestStatus::Confirmed,
            'confirmed_by' => $manager->getKey(),
            'confirmed_at' => '2026-12-18 08:00:00',
            'document_id' => $request->getKey(),
            'order_document_id' => $order->getKey(),
        ]);

        $text = ParentalLeaveOrderText::for($leave->fresh(['employee', 'document', 'orderDocument', 'leaveRequestType']));

        $this->assertSame('14', $text['orderNumber']);
        $this->assertSame('2026 m. gruodžio mėn. 18 d. Nr. 14', $text['dateLineLt']);
        $this->assertSame('Šiauliai', $text['place']);
        $this->assertStringContainsString('vyr. buhalterei Žanetai Jocienei', $text['bodyLt']);
        $this->assertStringContainsString('Darbo kodekso 138 straipsnį', $text['bodyLt']);
        $this->assertStringContainsString('2026 m. gruodžio mėn. 31 d.', $text['bodyLt']);
        $this->assertStringContainsString('Žanetos Jocienės 2026 m. gruodžio mėn. 18 d. prašymą', $text['bodyLt']);
        $this->assertStringContainsString('Article 138 of the Labour Code', $text['bodyEn']);
        $this->assertStringContainsString('31 December 2026', $text['bodyEn']);

        $pdf = LeaveRequestOrderPdfGenerator::generate($leave->fresh(['employee', 'document', 'orderDocument', 'leaveRequestType', 'confirmedBy']));
        $parsed = (new Parser)->parseContent($pdf)->getText();

        $this->assertStringContainsString('DIREKTORIAUS / DIRECTOR\'S', $parsed);
        $this->assertStringContainsString('ĮSAKYMAS / ORDER', $parsed);
        $this->assertStringContainsString('DĖL PAPILDOMOS POILSIO DIENOS SUTEIKIMO', $parsed);
        $this->assertStringContainsString('306740042', $parsed);
        $this->assertStringNotContainsString('Company code', $parsed);
        $this->assertStringNotContainsString('Įmonės kodas', $parsed);
        $this->assertStringContainsString('Žanetos Jocienės', $parsed);
        $this->assertStringContainsString('Direktorius', $parsed);
        $this->assertStringNotContainsString('Vadovaudamasis', $parsed);
        $this->assertStringNotContainsString('AT-', $parsed);

        $stamped = DocumentApprover::stampPdf($pdf, $manager);
        $stampedText = (new Parser)->parseContent($stamped)->getText();
        $this->assertStringContainsString('Patvirtinta', $stampedText);
        $this->assertStringContainsString('Approved', $stampedText);
        $this->assertStringNotContainsString('Dokumentą patvirtino', $stampedText);
        $this->assertStringNotContainsString('Document approved', $stampedText);
        $this->assertStringContainsString('DEIVIDAS ARMAN', $stampedText);
    }
}
