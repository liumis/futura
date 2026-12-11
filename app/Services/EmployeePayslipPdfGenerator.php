<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\EmployeeMonthlyPayment;
use App\Support\PdfBilingual;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;

class EmployeePayslipPdfGenerator
{
    /** @var array<int, string> */
    public const MONTH_NAMES_GENITIVE_LT = PayrollAccrualJournalPdfGenerator::MONTH_NAMES_GENITIVE_LT;

    public static function generate(EmployeeMonthlyPayment $payment): string
    {
        $payload = self::build($payment);

        return Pdf::loadView('pdf.employee-payslip', $payload)
            ->setPaper('a4', 'portrait')
            ->output();
    }

    /**
     * @return array<string, mixed>
     */
    public static function build(EmployeeMonthlyPayment $payment): array
    {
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

        $earnings = [
            ['label' => PdfBilingual::pair('Darbo užmokestis', 'Salary'), 'amount' => $base],
            ['label' => PdfBilingual::pair('Atostoginiai', 'Holiday pay'), 'amount' => 0.0],
            ['label' => PdfBilingual::pair('Kompensacija', 'Compensation'), 'amount' => 0.0],
            ['label' => PdfBilingual::pair('Liga', 'Sick leave'), 'amount' => 0.0],
            ['label' => PdfBilingual::pair('Priedai', 'Bonuses'), 'amount' => $bonus],
        ];
        $earningsTotal = round(array_sum(array_column($earnings, 'amount')), 2);
        if (abs($earningsTotal - $gross) > 0.009) {
            // Keep Viso aligned to payroll gross when base+bonus differ from snapshot.
            $earningsTotal = $gross;
        }

        $deductions = [
            ['label' => PdfBilingual::pair('Pajamų mokestis (GPM) 20%', 'Personal income tax (GPM) 20%'), 'amount' => $gpm],
            ['label' => PdfBilingual::pair('Valstyb. Soc. Draud. (VSD)', 'State social insurance (VSD)'), 'amount' => $vsd],
            ['label' => PdfBilingual::pair('Prival. Sveik. Draud. (PSD)', 'Compulsory health insurance (PSD)'), 'amount' => $psd],
            ['label' => PdfBilingual::pair('Pens. kaupimas 3%', 'Pension accumulation 3%'), 'amount' => $pillar],
        ];
        $deductionsTotal = round(array_sum(array_column($deductions, 'amount')), 2);

        $company = CompanySetting::instance();
        $employerRatePct = rtrim(rtrim(number_format($tax['employer_sodra_rate'] * 100, 2, '.', ''), '0'), '.');

        return [
            't' => self::labels(),
            'logoDataUri' => self::logoDataUri(),
            'companyName' => (string) ($company->company_name ?: 'Įmonė'),
            'companyId' => (string) ($company->company_id ?? ''),
            'companyAddress' => (string) ($company->company_address ?? ''),
            'companyEmail' => (string) ($company->company_email ?? ''),
            'companyPhone' => (string) ($company->company_phone ?? ''),
            'employeeName' => $employee->fullName(),
            'periodLabel' => PdfBilingual::pair(
                sprintf('Už %d m. %s mėn.', $year, $monthGenitive),
                'For '.$paymentDate->format('F Y')
            ),
            'baseSalary' => $base,
            'npd' => $npd,
            'earnings' => $earnings,
            'earningsTotal' => $earningsTotal,
            'deductions' => $deductions,
            'deductionsTotal' => $deductionsTotal,
            'netAmount' => $net,
            'sodraEmployer' => $sodraEmployer,
            'sodraEmployerLabel' => PdfBilingual::pair('SODRA ('.$employerRatePct.'%)', 'Employer Sodra ('.$employerRatePct.'%)'),
            'paymentId' => (int) $payment->getKey(),
            'generatedAt' => now()->format('Y-m-d H:i'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return PdfBilingual::merge([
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
