<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Support\PdfBilingual;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;

final class LeavePaymentCalculationPdfGenerator
{
    /**
     * @param  array<string, mixed>  $calculation
     */
    public static function generate(LeaveRequest $leave, array $calculation): string
    {
        $leave->loadMissing(['employee', 'leaveRequestType']);
        $company = CompanySetting::instance();
        $employee = $leave->employee instanceof Employee ? $leave->employee : null;
        $leaveType = $leave->leaveRequestType instanceof LeaveRequestType
            ? $leave->leaveRequestType
            : null;

        $source = (string) ($calculation['source'] ?? 'none');
        $sourceLabel = match ($source) {
            'vdu_payments' => PdfBilingual::pair('VDU iš darbo užmokesčio', 'VDU from payroll'),
            'contract_fallback' => PdfBilingual::pair('Sutarties bazė (atsarginis)', 'Contract base (fallback)'),
            'mixed_fallback_contract' => PdfBilingual::pair('Mišrus / sutarties atsarginis', 'Mixed / contract fallback'),
            'insufficient_data' => PdfBilingual::pair('Nepakanka duomenų', 'Insufficient data'),
            'unpaid_type' => PdfBilingual::pair('Neapmokamas tipas', 'Unpaid type'),
            default => $source,
        };

        return Pdf::loadView('pdf.leave-payment-vdu-calculation', [
            'leaveRequestId' => $leave->getKey(),
            'companyName' => filled($company->company_name) ? (string) $company->company_name : 'Darbdavys',
            'companyId' => $company->company_id,
            'employeeName' => $employee?->fullName() ?: '—',
            'leaveTypeName' => $leaveType?->name ?: '—',
            'leaveFrom' => filled($leave->date_from) ? Carbon::parse($leave->date_from)->toDateString() : '—',
            'leaveTo' => filled($leave->date_to) ? Carbon::parse($leave->date_to)->toDateString() : '—',
            'leaveWorkingDays' => (int) ($calculation['leave_working_days'] ?? 0),
            'periodFrom' => $calculation['period_from'] ?? '—',
            'periodTo' => $calculation['period_to'] ?? '—',
            'periodEarnings' => (float) ($calculation['period_earnings'] ?? 0),
            'periodEarningsRaw' => (float) ($calculation['period_earnings_raw'] ?? 0),
            'periodExcludedPay' => (float) ($calculation['period_excluded_pay'] ?? 0),
            'periodWorkedDays' => (float) ($calculation['period_worked_days'] ?? 0),
            'periodExcludedDays' => (float) ($calculation['period_excluded_days'] ?? 0),
            'dailyVdu' => (float) ($calculation['daily_vdu'] ?? 0),
            'gross' => (float) ($calculation['gross'] ?? 0),
            'months' => is_array($calculation['months'] ?? null) ? $calculation['months'] : [],
            'exclusions' => is_array($calculation['exclusions'] ?? null) ? $calculation['exclusions'] : [],
            'sourceLabel' => $sourceLabel,
            'generatedAt' => now()->format('Y-m-d H:i'),
            'docTitle' => PdfBilingual::pair(
                DocumentTemplate::text(DocumentTemplate::KEY_LEAVE_PAYMENT_VDU, 'title_lt', [], 'Atostoginių / VDU skaičiavimas'),
                DocumentTemplate::text(DocumentTemplate::KEY_LEAVE_PAYMENT_VDU, 'title_en', [], 'Leave pay / average wage (VDU) calculation'),
            ),
            'sectionMonthly' => PdfBilingual::pair(
                DocumentTemplate::text(DocumentTemplate::KEY_LEAVE_PAYMENT_VDU, 'section_monthly_lt', [], '1. Mėnesių suvestinė'),
                DocumentTemplate::text(DocumentTemplate::KEY_LEAVE_PAYMENT_VDU, 'section_monthly_en', [], '1. Monthly summary'),
            ),
            'sectionExcluded' => PdfBilingual::pair(
                DocumentTemplate::text(DocumentTemplate::KEY_LEAVE_PAYMENT_VDU, 'section_excluded_lt', [], '2. Išskirti laikotarpiai'),
                DocumentTemplate::text(DocumentTemplate::KEY_LEAVE_PAYMENT_VDU, 'section_excluded_en', [], '2. Excluded periods'),
            ),
            't' => DocumentTemplate::bilingualLabels(DocumentTemplate::KEY_LEAVE_PAYMENT_VDU, [
                'company_code' => 'Įmonės kodas',
                'working_days' => 'd. d.',
                'day' => 'd.',
                'payment' => 'Išmoka (bruto)',
                'no_months' => 'Nėra mėnesių duomenų.',
                'no_exclusions' => 'Šiame periode nėra išskirtų atostogų / nedarbingumo / mamadienio sumų.',
                'rule_note' => 'Pagal LR VDU skaičiavimo tvarką į vidurkį neįtraukiamas užmokestis už laiką, kai nedirbta (kasmetinės atostogos, mamadienis/tėvadienis, nedarbingumas ir pan.), o dienos skaičiuojamos tik faktiškai dirbtos.',
            ], [
                'company_code' => 'Company code',
                'working_days' => 'working days',
                'day' => 'day',
                'payment' => 'Payment (gross)',
                'no_months' => 'No monthly data.',
                'no_exclusions' => 'No excluded leave / sick / parental-day amounts in this period.',
                'rule_note' => 'Under Lithuanian average-wage rules, pay for non-worked time (annual leave, parental extra days, sick leave, etc.) is excluded from the VDU base, and only days actually worked are counted.',
            ]),
        ])
            ->setPaper('a4', 'portrait')
            ->output();
    }
}
