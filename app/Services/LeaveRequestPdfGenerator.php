<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Support\LeaveRequestPrasymasText;
use App\Support\PdfBilingual;
use Barryvdh\DomPDF\Facade\Pdf;

class LeaveRequestPdfGenerator
{
    public static function generate(LeaveRequest $leave): string
    {
        $leave->loadMissing(['employee', 'leaveRequestType']);
        $company = CompanySetting::instance();
        $employee = $leave->employee instanceof Employee ? $leave->employee : null;
        $text = LeaveRequestPrasymasText::for($leave);

        return Pdf::loadView('pdf.leave-request-prasymas', [
            'leaveRequestId' => $leave->getKey(),
            'employeeName' => $employee?->fullName() ?: '—',
            'companyName' => filled($company->company_name) ? (string) $company->company_name : 'Darbdavys',
            'directorTitle' => $text['directorTitle'],
            'directorName' => $text['directorName'],
            'addressee' => $text['addressee'],
            'titleLt' => $text['titleLt'],
            'titleEn' => $text['titleEn'],
            'documentDate' => $text['documentDate'],
            'bodyLt' => $text['bodyLt'],
            'bodyEn' => $text['bodyEn'],
            'showPayment' => $text['showPayment'],
            'paymentLt' => $text['paymentLt'],
            'paymentEn' => $text['paymentEn'],
            'comment' => trim((string) ($leave->comment ?? '')),
            't' => PdfBilingual::merge([
                'footer' => 'Sugeneruota sistemoje',
            ], [
                'footer' => 'Generated in system',
            ]),
        ])
            ->setPaper('a4', 'portrait')
            ->output();
    }
}
