<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Support\LeaveRequestPrasymasText;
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
            'employeeName' => $employee?->fullName() ?: '—',
            'employeePosition' => $employee?->positionLabel(),
            'companyName' => filled($company->company_name) ? (string) $company->company_name : 'Darbdavys',
            'addresseeLt' => $text['addresseeLt'],
            'addresseeEn' => $text['addresseeEn'],
            'titleLt' => $text['titleLt'],
            'titleEn' => $text['titleEn'],
            'documentDate' => $text['documentDate'],
            'bodyLt' => $text['bodyLt'],
            'bodyEn' => $text['bodyEn'],
            'showPayment' => $text['showPayment'],
            'paymentLt' => $text['paymentLt'],
            'paymentEn' => $text['paymentEn'],
            'comment' => trim((string) ($leave->comment ?? '')),
        ])
            ->setPaper('a4', 'portrait')
            ->output();
    }
}
