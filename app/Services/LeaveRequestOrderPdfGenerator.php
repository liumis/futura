<?php

namespace App\Services;

use App\Enums\LeavePaymentTiming;
use App\Models\CompanySetting;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Support\AnnualLeaveOrderText;
use App\Support\ParentalLeaveOrderText;
use App\Support\PdfBilingual;
use Barryvdh\DomPDF\Facade\Pdf;

class LeaveRequestOrderPdfGenerator
{
    public static function generate(LeaveRequest $leave): string
    {
        $leave->loadMissing(['employee', 'leaveRequestType', 'confirmedBy', 'document', 'orderDocument']);

        if (ParentalLeaveOrderText::isParental($leave)) {
            return Pdf::loadView('pdf.leave-request-parental-isakymas', ParentalLeaveOrderText::for($leave))
                ->setPaper('a4', 'portrait')
                ->output();
        }

        if (AnnualLeaveOrderText::isAnnual($leave)) {
            return Pdf::loadView('pdf.leave-request-parental-isakymas', AnnualLeaveOrderText::for($leave))
                ->setPaper('a4', 'portrait')
                ->output();
        }

        $company = CompanySetting::instance();
        $employee = $leave->employee instanceof Employee ? $leave->employee : null;
        $approver = $leave->confirmedBy;
        $approverName = $approver?->fullName() ?: (string) ($approver?->email ?? '—');
        $usesLeavePay = $leave->usesLeavePayTiming();
        $timing = $usesLeavePay && $leave->payment_timing instanceof LeavePaymentTiming
            ? $leave->payment_timing
            : ($usesLeavePay ? LeavePaymentTiming::WithSalary : null);

        $employeeName = $employee?->fullName() ?: '—';
        $employeePosition = $employee?->positionLabel();
        $leaveTypeName = $leave->leaveRequestType?->name ?: PdfBilingual::pair('Atostogos', 'Leave');
        $dateFrom = $leave->date_from?->format('Y-m-d') ?? '—';
        $dateTo = $leave->date_to?->format('Y-m-d') ?? '—';

        $template = DocumentTemplate::findByKey(DocumentTemplate::KEY_LEAVE_REQUEST_ISAKYMAS);
        $positionSuffixLt = filled($employeePosition)
            ? DocumentTemplateRenderer::field(
                $template,
                'position_suffix_lt',
                ['position' => $employeePosition],
                ' ({{position}})',
            )
            : '';
        $positionSuffixEn = filled($employeePosition)
            ? DocumentTemplateRenderer::field(
                $template,
                'position_suffix_en',
                ['position' => $employeePosition],
                ' ({{position}})',
            )
            : '';

        $vars = [
            'employee' => $employeeName,
            'position' => (string) ($employeePosition ?? ''),
            'position_suffix' => $positionSuffixLt,
            'leave_type' => $leaveTypeName,
            'from' => $dateFrom,
            'to' => $dateTo,
        ];
        $varsEn = [
            ...$vars,
            'position_suffix' => $positionSuffixEn,
        ];

        return Pdf::loadView('pdf.leave-request-isakymas', [
            'leaveRequestId' => $leave->getKey(),
            'orderNumber' => 'AT-'.$leave->getKey().'/'.now()->format('Y'),
            'employeeName' => $employeeName,
            'employeePosition' => $employeePosition,
            'leaveTypeName' => $leaveTypeName,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'comment' => trim((string) ($leave->comment ?? '')),
            'showPaymentTiming' => $timing instanceof LeavePaymentTiming,
            'paymentTimingLabel' => $timing instanceof LeavePaymentTiming
                ? PdfBilingual::pair($timing->labelLt(), $timing->label())
                : null,
            'approverName' => $approverName !== '' ? $approverName : '—',
            'companyName' => filled($company->company_name) ? (string) $company->company_name : 'Darbdavys',
            'companyAddress' => $company->company_address,
            'companyId' => $company->company_id,
            'generatedAt' => now()->format('Y-m-d'),
            'prasymasDocumentId' => $leave->document_id,
            'headingLt' => DocumentTemplateRenderer::field($template, 'heading_lt', [], 'Įsakymas'),
            'headingEn' => DocumentTemplateRenderer::field($template, 'heading_en', [], 'Order'),
            'introLt' => DocumentTemplateRenderer::field(
                $template,
                'intro_lt',
                [],
                'Vadovaudamasis Lietuvos Respublikos darbo kodeksu ir įmonės vidaus tvarka, ĮSAKAU:',
            ),
            'introEn' => DocumentTemplateRenderer::field(
                $template,
                'intro_en',
                [],
                'In accordance with the Labour Code of the Republic of Lithuania and the company\'s internal rules, I HEREBY ORDER:',
            ),
            'point1Lt' => DocumentTemplateRenderer::field(
                $template,
                'point1_lt',
                $vars,
                '1. Suteikti darbuotojui {{employee}}{{position_suffix}} {{leave_type}} nuo {{from}} iki {{to}} (imtinai).',
            ),
            'point1En' => DocumentTemplateRenderer::field(
                $template,
                'point1_en',
                $varsEn,
                '1. To grant employee {{employee}}{{position_suffix}} {{leave_type}} from {{from}} to {{to}} (inclusive).',
            ),
            'point2Lt' => DocumentTemplateRenderer::field(
                $template,
                'point2_lt',
                [],
                '2. Personalo / buhalterijos tarnybai užtikrinti šio įsakymo vykdymą.',
            ),
            'point2En' => DocumentTemplateRenderer::field(
                $template,
                'point2_en',
                [],
                '2. The HR / accounting department shall ensure the execution of this order.',
            ),
            't' => PdfBilingual::merge([
                'company_code' => 'Įmonės kodas',
            ], [
                'company_code' => 'Company code',
            ]),
        ])
            ->setPaper('a4', 'portrait')
            ->output();
    }
}
