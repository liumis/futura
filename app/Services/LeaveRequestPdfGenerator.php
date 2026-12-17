<?php

namespace App\Services;

use App\Enums\LeavePaymentTiming;
use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Support\PdfBilingual;
use Barryvdh\DomPDF\Facade\Pdf;

class LeaveRequestPdfGenerator
{
    public static function generate(LeaveRequest $leave): string
    {
        $leave->loadMissing(['employee', 'leaveRequestType']);
        $company = CompanySetting::instance();
        $employee = $leave->employee instanceof Employee ? $leave->employee : null;
        $timing = $leave->payment_timing instanceof LeavePaymentTiming
            ? $leave->payment_timing
            : LeavePaymentTiming::BeforeLeave;

        return Pdf::loadView('pdf.leave-request-prasymas', [
            'leaveRequestId' => $leave->getKey(),
            'employeeName' => $employee?->fullName() ?: '—',
            'employeePosition' => $employee?->positionLabel(),
            'leaveTypeName' => $leave->leaveRequestType?->name ?: PdfBilingual::pair('Atostogos', 'Leave'),
            'dateFrom' => $leave->date_from?->format('Y-m-d') ?? '—',
            'dateTo' => $leave->date_to?->format('Y-m-d') ?? '—',
            'comment' => trim((string) ($leave->comment ?? '')),
            'paymentTimingLabel' => PdfBilingual::pair($timing->labelLt(), $timing->label()),
            'paymentTimingSentenceLt' => $timing->requestSentenceLt(),
            'paymentTimingSentenceEn' => $timing->requestSentenceEn(),
            'companyName' => filled($company->company_name) ? (string) $company->company_name : 'Darbdavys',
            'companyAddress' => $company->company_address,
            'companyId' => $company->company_id,
            'generatedAt' => now()->format('Y-m-d'),
            't' => PdfBilingual::merge([
                'company_code' => 'Įmonės kodas',
                'footer' => 'Sugeneruota sistemoje',
            ], [
                'company_code' => 'Company code',
                'footer' => 'Generated in system',
            ]),
        ])
            ->setPaper('a4', 'portrait')
            ->output();
    }
}
