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

class ShareholderBonusDecisionPdfGenerator
{
    public static function generate(EmployeeMonthlyPayment $payment): string
    {
        return Pdf::loadView('pdf.shareholder-bonus-sprendimas', self::build($payment))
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
        $companyName = filled($company->company_name) ? (string) $company->company_name : 'Darbdavys';
        $periodLt = sprintf('%d m. %s mėn.', $paymentDate->year, $monthGenitive);
        $periodEn = $paymentDate->format('F Y');
        $bonusAmount = Money::format($bonus);
        $paymentDateStr = $paymentDate->toDateString();

        $key = DocumentTemplate::KEY_SHAREHOLDER_BONUS_SPRENDIMAS;
        $positionSuffixLt = filled($employeePosition)
            ? DocumentTemplate::text($key, 'position_suffix_lt', ['position' => $employeePosition], ' ({{position}})')
            : '';
        $positionSuffixEn = filled($employeePosition)
            ? DocumentTemplate::text($key, 'position_suffix_en', ['position' => $employeePosition], ' ({{position}})')
            : '';

        $varsLt = [
            'company_name' => $companyName,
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
            'decisionNumber' => 'AS-'.$payment->getKey().'/'.$paymentDate->format('Y'),
            'employeeName' => $employeeName,
            'employeePosition' => $employeePosition,
            'bonusAmount' => $bonusAmount,
            'bonusAmountRaw' => $bonus,
            'periodLabel' => $periodLt,
            'periodLabelEn' => $periodEn,
            'headingLt' => DocumentTemplate::text($key, 'heading_lt', [], 'Akcininkų sprendimas'),
            'headingEn' => DocumentTemplate::text($key, 'heading_en', [], 'Shareholders\' decision'),
            'introLt' => DocumentTemplate::text($key, 'intro_lt', $varsLt, '{{company_name}} akcininkai, vadovaudamiesi Lietuvos Respublikos įstatymais ir bendrovės steigimo dokumentais, NUSPRENDŽIA:'),
            'introEn' => DocumentTemplate::text($key, 'intro_en', $varsEn, 'The shareholders of {{company_name}}, acting in accordance with the laws of the Republic of Lithuania and the company\'s constitutional documents, HEREBY RESOLVE:'),
            'point1Lt' => DocumentTemplate::text($key, 'point1_lt', $varsLt, '1. Patvirtinti generalinio direktoriaus / vadovo {{employee}}{{position_suffix}} priedo (premijos) mokėjimą {{bonus_amount}} už {{period_lt}}.'),
            'point1En' => DocumentTemplate::text($key, 'point1_en', $varsEn, '1. To approve the payment of a bonus of {{bonus_amount}} to the general manager / head {{employee}}{{position_suffix}} for {{period_en}}.'),
            'point2Lt' => DocumentTemplate::text($key, 'point2_lt', $varsLt, '2. Įpareigoti generalinį direktorių / vadovą užtikrinti, kad priedas būtų apskaičiuotas, apmokestintas ir išmokėtas pagal galiojančius teisės aktus kartu su {{period_lt}} darbo užmokesčiu arba {{payment_date}}.'),
            'point2En' => DocumentTemplate::text($key, 'point2_en', $varsEn, '2. To instruct the general manager / head to ensure that the bonus is calculated, taxed and paid in accordance with applicable law together with the {{period_en}} salary or on {{payment_date}}.'),
            'draftNoteLt' => DocumentTemplate::text($key, 'draft_note_lt', [], 'Šis dokumentas pasirašomas akcininkų posėdyje / sprendimo procedūroje už sistemos ribų. Sistemoje saugoma projekto versija be vidinio patvirtinimo.'),
            'draftNoteEn' => DocumentTemplate::text($key, 'draft_note_en', [], 'This document is signed at the shareholders\' meeting / decision procedure outside the system. The system stores a draft version without internal approval.'),
            'sigShareholder' => PdfBilingual::pair(
                DocumentTemplate::text($key, 'sig_shareholder_lt', [], 'Akcininkas'),
                DocumentTemplate::text($key, 'sig_shareholder_en', [], 'Shareholder'),
            ),
            't' => DocumentTemplate::bilingualLabels($key, [
                'company_code' => 'Įmonės kodas',
            ], [
                'company_code' => 'Company code',
            ]),
            'paymentDate' => $paymentDateStr,
            'comment' => trim((string) ($payment->comment ?? '')),
            'companyName' => $companyName,
            'companyAddress' => $company->company_address,
            'companyId' => $company->company_id,
            'generatedAt' => now()->format('Y-m-d'),
            'paymentId' => (int) $payment->getKey(),
        ];
    }
}
