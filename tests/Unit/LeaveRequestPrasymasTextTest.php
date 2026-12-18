<?php

namespace Tests\Unit;

use App\Enums\LeavePaymentTiming;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Support\LeaveRequestPrasymasText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class LeaveRequestPrasymasTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_annual_leave_matches_formal_bilingual_template(): void
    {
        $director = Employee::query()->create([
            'name' => 'Deividas',
            'surname' => 'Arman',
            'position' => 'Direktorius',
            'position_en' => 'Director',
            'is_general_manager' => true,
        ]);

        $type = LeaveRequestType::query()->create([
            'name' => 'Kasmetinės atostogos',
            'timesheet_code' => 'A',
        ]);

        $employee = Employee::query()->create([
            'name' => 'Jonas',
            'surname' => 'Jonaitis',
        ]);

        $leave = LeaveRequest::query()->create([
            'employee_id' => $employee->getKey(),
            'leave_request_type_id' => $type->getKey(),
            'date_from' => '2026-11-16',
            'date_to' => '2026-11-18',
            'payment_timing' => LeavePaymentTiming::WithSalary,
        ]);
        $leave->forceFill(['created_at' => Carbon::parse('2026-11-13 10:00:00')])->saveQuietly();

        $text = LeaveRequestPrasymasText::for($leave->fresh(), $director);

        $this->assertSame('Direktorius / Director', $text['directorTitle']);
        $this->assertSame('Deividas Arman', $text['directorName']);
        $this->assertSame('DĖL KASMETINIŲ ATOSTOGŲ', $text['titleLt']);
        $this->assertSame('FOR ANNUAL LEAVE', $text['titleEn']);
        $this->assertSame('2026.11.13', $text['documentDate']);
        $this->assertSame(3, $text['workingDays']);
        $this->assertStringContainsString('3 (tris) darbo dienas', $text['bodyLt']);
        $this->assertStringContainsString('2026 m. lapkričio 16 d.', $text['bodyLt']);
        $this->assertStringContainsString('2026 m. lapkričio 18 d. imtinai', $text['bodyLt']);
        $this->assertStringContainsString('3 (three) working days', $text['bodyEn']);
        $this->assertStringContainsString('16 November 2026', $text['bodyEn']);
        $this->assertSame(
            'Atostoginius, prašau išmokėti kartu su lapkričio mėn. atlyginimu.',
            $text['paymentLt'],
        );
        $this->assertSame(
            'Please pay the holiday pay together with the November salary.',
            $text['paymentEn'],
        );
    }
}
