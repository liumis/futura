<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\EmployeeMonthlyPayment;
use App\Support\Money;
use App\Support\PdfBilingual;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;

class EmployeeBonusOrderPdfGenerator
{
    public static function generate(EmployeeMonthlyPayment $payment): string
    {
        return Pdf::loadView('pdf.employee-bonus-isakymas', self::build($payment))
            ->setPaper('a4', 'portrait')
            ->output();
    }

    /**
     * @return array<string, mixed>
     */
    public static function build(EmployeeMonthlyPayment $payment): array
    {
        $payment->loadMissing('employee');
        $employee = $payment->employee instanceof Employee ? $payment->employee : null;
        $company = CompanySetting::instance();
        $paymentDate = Carbon::parse((string) $payment->payment_date)->startOfDay();
        $monthGenitive = PayrollAccrualJournalPdfGenerator::MONTH_NAMES_GENITIVE_LT[(int) $paymentDate->month]
            ?? $paymentDate->format('F');

        $bonus = round((float) ($payment->bonus_payment ?? 0), 2);
        $employeeName = $employee?->fullName() ?: '—';
        $employeePosition = $employee?->positionLabel();
        $periodLt = sprintf('%d m. %s mėn.', $paymentDate->year, $monthGenitive);
        $periodEn = $paymentDate->format('F Y');
        $bonusAmount = Money::format($bonus);
        $paymentDateStr = $paymentDate->toDateString();

        $key = DocumentTemplate::KEY_EMPLOYEE_BONUS_ISAKYMAS;
        $positionSuffixLt = filled($employeePosition)
            ? DocumentTemplate::text($key, 'position_suffix_lt', ['position' => $employeePosition], ' ({{position}})')
            : '';
        $positionSuffixEn = filled($employeePosition)
            ? DocumentTemplate::text($key, 'position_suffix_en', ['position' => $employeePosition], ' ({{position}})')
            : '';

        $varsLt = [
            'employee' => $employeeName,
            'position' => (string) ($employeePosition ?? ''),
            'position_suffix' => $positionSuffixLt,
            'bonus_amount' => $bonusAmount,
            'period_lt' => $periodLt,
            'period_en' => $periodEn,
            'payment_date' => $paymentDateStr,
        ];
        $varsEn = [...$varsLt, 'position_suffix' => $positionSuffixEn];

        return [
            'orderNumber' => 'PR-'.$payment->getKey().'/'.$paymentDate->format('Y'),
            'employeeName' => $employeeName,
            'employeePosition' => $employeePosition,
            'bonusAmount' => $bonusAmount,
            'bonusAmountRaw' => $bonus,
            'periodLabel' => $periodLt,
            'periodLabelEn' => $periodEn,
            'headingLt' => DocumentTemplate::text($key, 'heading_lt', [], 'Įsakymas'),
            'headingEn' => DocumentTemplate::text($key, 'heading_en', [], 'Order'),
            'introLt' => DocumentTemplate::text($key, 'intro_lt', $varsLt, 'Vadovaudamasis Lietuvos Respublikos darbo kodeksu, kolektyvine sutartimi (jei taikoma) ir įmonės vidaus tvarka, ĮSAKAU:'),
            'introEn' => DocumentTemplate::text($key, 'intro_en', $varsEn, 'In accordance with the Labour Code of the Republic of Lithuania, the collective agreement (if applicable) and the company\'s internal rules, I HEREBY ORDER:'),
            'point1Lt' => DocumentTemplate::text($key, 'point1_lt', $varsLt, '1. Išmokėti darbuotojui {{employee}}{{position_suffix}} priedą (premiją) {{bonus_amount}} už {{period_lt}}.'),
            'point1En' => DocumentTemplate::text($key, 'point1_en', $varsEn, '1. To pay employee {{employee}}{{position_suffix}} a bonus of {{bonus_amount}} for {{period_en}}.'),
            'point2Lt' => DocumentTemplate::text($key, 'point2_lt', $varsLt, '2. Personalo ir buhalterijos tarnyboms apskaičiuoti mokesčius, įtraukti priedą į {{period_lt}} darbo užmokestį ir išmokėti kartu su darbo užmokesčiu arba pagal nurodytą mokėjimo datą {{payment_date}}.'),
            'point2En' => DocumentTemplate::text($key, 'point2_en', $varsEn, '2. The HR and accounting departments shall calculate the taxes, include the bonus in the {{period_en}} payroll and pay it together with the salary or on the specified payment date {{payment_date}}.'),
            'sigDirector' => PdfBilingual::pair(
                DocumentTemplate::text($key, 'sig_director_lt', [], 'Generalinis direktorius / įgaliotas asmuo'),
                DocumentTemplate::text($key, 'sig_director_en', [], 'General Manager / authorised person'),
            ),
            'sigDate' => PdfBilingual::pair(
                DocumentTemplate::text($key, 'sig_date_lt', [], 'Data'),
                DocumentTemplate::text($key, 'sig_date_en', [], 'Date'),
            ),
            't' => DocumentTemplate::bilingualLabels($key, [
                'company_code' => 'Įmonės kodas',
            ], [
                'company_code' => 'Company code',
            ]),
            'paymentDate' => $paymentDateStr,
            'comment' => trim((string) ($payment->comment ?? '')),
            'companyName' => filled($company->company_name) ? (string) $company->company_name : 'Darbdavys',
            'companyAddress' => $company->company_address,
            'companyId' => $company->company_id,
            'generatedAt' => now()->format('Y-m-d'),
            'paymentId' => (int) $payment->getKey(),
        ];
    }
}
