<?php

namespace App\Services;

use App\Enums\LeaveRequestStatus;
use App\Models\CompanySetting;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\EmployeeMonthlyPayment;
use App\Models\LeaveRequest;
use App\Models\LeaveRequestType;
use App\Support\PdfBilingual;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;

class EmployeePayslipPdfGenerator
{
    /** @var array<int, string> */
    public const MONTH_NAMES_GENITIVE_LT = PayrollAccrualJournalPdfGenerator::MONTH_NAMES_GENITIVE_LT;

    public const LANG_LT = 'lt';

    public const LANG_EN = 'en';

    public const LANG_BILINGUAL = 'lt_en';

    public static function generate(EmployeeMonthlyPayment $payment, string $lang = self::LANG_BILINGUAL): string
    {
        $payload = self::build($payment, $lang);

        return Pdf::loadView('pdf.employee-payslip', $payload)
            ->setPaper('a4', 'portrait')
            ->output();
    }

    /**
     * @return array<string, mixed>
     */
    public static function build(EmployeeMonthlyPayment $payment, string $lang = self::LANG_BILINGUAL): array
    {
        $text = static fn (string $lt, string $en): string => self::text($lt, $en, $lang);

        $payment->loadMissing('employee');
        $employee = $payment->employee;

        if (! $employee instanceof Employee) {
            throw new \InvalidArgumentException('Payment has no employee.');
        }

        $paymentDate = Carbon::parse((string) $payment->payment_date)->startOfDay();
        $year = (int) $paymentDate->year;
        $month = (int) $paymentDate->month;
        $monthGenitive = self::MONTH_NAMES_GENITIVE_LT[$month] ?? $paymentDate->format('F');

        $base = round((float) ($payment->base_salary ?? 0), 2);
        $bonus = $payment->bonus_payment !== null ? round((float) $payment->bonus_payment, 2) : 0.0;
        $gross = $payment->gross_amount !== null
            ? round((float) $payment->gross_amount, 2)
            : round($base + $bonus, 2);

        $calculator = app(LithuanianPayrollCalculator::class);
        $tax = $calculator->calculate($gross, $employee, year: $year);

        $npd = $payment->npd_amount !== null ? round((float) $payment->npd_amount, 2) : $tax['npd'];
        $gpm = $payment->gpm_amount !== null ? round((float) $payment->gpm_amount, 2) : $tax['gpm'];
        $net = $payment->net_amount !== null ? round((float) $payment->net_amount, 2) : $tax['net'];
        $sodraEmployer = $payment->sodra_employer_amount !== null
            ? round((float) $payment->sodra_employer_amount, 2)
            : $tax['sodra_employer'];

        $psd = $tax['sodra_health'];
        $vsdBase = round($gross * 0.1252, 2);
        $pillar = round(max(0, $tax['sodra_pension'] - $vsdBase), 2);
        $vsd = $vsdBase;

        // Prefer stored employee Sodra total if present; keep PSD/VSD/pillar split from rates.
        if ($payment->sodra_employee_amount !== null) {
            $storedSodra = round((float) $payment->sodra_employee_amount, 2);
            $splitTotal = round($psd + $vsd + $pillar, 2);
            if (abs($storedSodra - $splitTotal) > 0.05) {
                // Scale split to match stored total.
                if ($splitTotal > 0) {
                    $factor = $storedSodra / $splitTotal;
                    $psd = round($psd * $factor, 2);
                    $vsd = round($vsd * $factor, 2);
                    $pillar = round($storedSodra - $psd - $vsd, 2);
                }
            }
        }

        $leavePay = self::leavePayForMonth($employee, $year, $month);
        $salary = round($gross - $bonus - $leavePay['holiday'] - $leavePay['rest_days'] - $leavePay['sick'], 2);
        if ($salary < 0) {
            $salary = $base;
            $leavePay = ['holiday' => 0.0, 'rest_days' => 0.0, 'sick' => 0.0];
        }

        $labels = self::labels($lang);
        $line = static fn (string $field, string $fallbackLt, string $fallbackEn): string => self::text(
            DocumentTemplate::text(DocumentTemplate::KEY_EMPLOYEE_PAYSLIP, $field.'_lt', [], $fallbackLt),
            DocumentTemplate::text(DocumentTemplate::KEY_EMPLOYEE_PAYSLIP, $field.'_en', [], $fallbackEn),
            $lang,
        );

        $earnings = [
            ['label' => $line('earning_salary', 'Darbo užmokestis', 'Salary'), 'amount' => $salary],
            ['label' => $line('earning_holiday', 'Atostoginiai', 'Holiday pay'), 'amount' => $leavePay['holiday']],
            ['label' => $line('earning_rest_days', 'Papildomos poilsio dienos', 'Additional days off'), 'amount' => $leavePay['rest_days']],
            ['label' => $text('Kompensacija', 'Compensation'), 'amount' => 0.0],
            ['label' => $line('earning_sick', 'Liga', 'Sick leave'), 'amount' => $leavePay['sick']],
            ['label' => $line('earning_bonus', 'Priedai', 'Bonuses'), 'amount' => $bonus],
        ];
        $earningsTotal = round(array_sum(array_column($earnings, 'amount')), 2);
        if (abs($earningsTotal - $gross) > 0.009) {
            // Keep Viso aligned to payroll gross when base+bonus differ from snapshot.
            $earningsTotal = $gross;
        }

        $deductions = [
            ['label' => $line('deduction_gpm', 'Pajamų mokestis (GPM) 20%', 'Personal income tax (GPM) 20%'), 'amount' => $gpm],
            ['label' => $line('deduction_vsd', 'Valstyb. Soc. Draud. (VSD)', 'State social insurance (VSD)'), 'amount' => $vsd],
            ['label' => $line('deduction_psd', 'Prival. Sveik. Draud. (PSD)', 'Compulsory health insurance (PSD)'), 'amount' => $psd],
            ['label' => $line('deduction_pillar', 'Pens. kaupimas 3%', 'Pension accumulation 3%'), 'amount' => $pillar],
        ];
        $deductionsTotal = round(array_sum(array_column($deductions, 'amount')), 2);

        $company = CompanySetting::instance();
        $employerRatePct = rtrim(rtrim(number_format($tax['employer_sodra_rate'] * 100, 2, '.', ''), '0'), '.');

        $period = $paymentDate->format('Y-m');
        $periodLt = DocumentTemplate::text(
            DocumentTemplate::KEY_EMPLOYEE_PAYSLIP,
            'period_lt',
            ['period' => $period, 'year' => $year, 'month_genitive' => $monthGenitive],
            'Už {{period}}',
        );
        $periodEn = DocumentTemplate::text(
            DocumentTemplate::KEY_EMPLOYEE_PAYSLIP,
            'period_en',
            ['period' => $period, 'month_year_en' => $period],
            'For {{period}}',
        );

        return [
            'lang' => $lang === self::LANG_EN ? 'en' : 'lt',
            't' => $labels,
            'logoDataUri' => self::logoDataUri(),
            'companyName' => (string) ($company->company_name ?: 'Įmonė'),
            'companyId' => (string) ($company->company_id ?? ''),
            'companyAddress' => (string) ($company->company_address ?? ''),
            'companyEmail' => (string) ($company->company_email ?? ''),
            'companyPhone' => (string) ($company->company_phone ?? ''),
            'employeeName' => $employee->fullName(),
            'periodLabel' => $text($periodLt, $periodEn),
            'baseSalary' => $base,
            'npd' => $npd,
            'earnings' => $earnings,
            'earningsTotal' => $earningsTotal,
            'deductions' => $deductions,
            'deductionsTotal' => $deductionsTotal,
            'netAmount' => $net,
            'sodraEmployer' => $sodraEmployer,
            'sodraEmployerLabel' => $text('SODRA ('.$employerRatePct.'%)', 'Employer Sodra ('.$employerRatePct.'%)'),
            'paymentId' => (int) $payment->getKey(),
            'generatedAt' => now()->format('Y-m-d H:i'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(string $lang = self::LANG_BILINGUAL): array
    {
        [$lt, $en] = DocumentTemplate::languageDictionaries(DocumentTemplate::KEY_EMPLOYEE_PAYSLIP, [
            'title' => 'Atsiskaitymo lapelis',
            'company_code' => 'įm. k.',
            'base_salary' => 'Etatinis atlyginimas',
            'npd' => 'Pritaikytas NPD+PNPD',
            'earnings' => 'Priskaitymai',
            'deductions' => 'Atskaitymai',
            'amount' => 'Suma, Eur.',
            'total' => 'Viso:',
            'payout' => 'Išmokėti:',
            'generated' => 'Sugeneruota sistemoje',
        ], [
            'title' => 'Payslip',
            'company_code' => 'company code',
            'base_salary' => 'Base salary',
            'npd' => 'Applied NPD+PNPD',
            'earnings' => 'Earnings',
            'deductions' => 'Deductions',
            'amount' => 'Amount, EUR',
            'total' => 'Total:',
            'payout' => 'Net pay:',
            'generated' => 'Generated in system',
        ]);

        return match ($lang) {
            self::LANG_LT => $lt,
            self::LANG_EN => $en,
            default => PdfBilingual::merge($lt, $en),
        };
    }

    public static function text(string $lt, string $en, string $lang): string
    {
        return match ($lang) {
            self::LANG_LT => $lt,
            self::LANG_EN => $en,
            default => PdfBilingual::pair($lt, $en),
        };
    }

    /**
     * Confirmed leave pay accrued in the month (by leave start date), split the way the DU journal does.
     *
     * @return array{holiday: float, rest_days: float, sick: float}
     */
    public static function leavePayForMonth(Employee $employee, int $year, int $month): array
    {
        $totals = ['holiday' => 0.0, 'rest_days' => 0.0, 'sick' => 0.0];

        $leaves = LeaveRequest::query()
            ->with('leaveRequestType')
            ->where('employee_id', $employee->getKey())
            ->where('status', LeaveRequestStatus::Confirmed)
            ->whereNotNull('payment_gross')
            ->whereYear('date_from', $year)
            ->whereMonth('date_from', $month)
            ->get();

        foreach ($leaves as $leave) {
            $type = $leave->leaveRequestType;
            $name = $type instanceof LeaveRequestType ? mb_strtolower((string) $type->name) : '';
            $bucket = match (true) {
                str_contains($name, 'mamadien'), str_contains($name, 'tėvadien'), str_contains($name, 'poilsio') => 'rest_days',
                str_contains($name, 'nedarbing'), str_contains($name, 'liga') => 'sick',
                str_contains($name, 'kasmetin') => 'holiday',
                default => null,
            };
            if ($bucket !== null) {
                $totals[$bucket] = round($totals[$bucket] + (float) $leave->payment_gross, 2);
            }
        }

        return $totals;
    }

    public static function formatEur(float $amount): string
    {
        return number_format($amount, 2, ',', ' ');
    }

    private static function logoDataUri(): ?string
    {
        $pngPath = public_path('images/logo-invoice.png');

        if (is_readable($pngPath)) {
            $contents = file_get_contents($pngPath);
            if ($contents !== false) {
                return 'data:image/png;base64,'.base64_encode($contents);
            }
        }

        return null;
    }
}
