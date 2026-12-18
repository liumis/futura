<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\EmployeeContract;
use Barryvdh\DomPDF\Facade\Pdf;

class EmployeeContractTerminationPdfGenerator
{
    public static function generate(EmployeeContract $contract): string
    {
        $contract->loadMissing('employee');
        $employee = $contract->employee instanceof Employee ? $contract->employee : null;

        ActivityLogger::logReportDownloaded('Employee contract termination PDF', 'pdf', $contract, [
            'employee' => $employee?->fullName(),
            'contract_id' => $contract->getKey(),
        ]);

        return Pdf::loadView('pdf.employee-contract-termination', [
            'contract' => $contract,
            'employee' => $employee,
            'company' => CompanySetting::instance(),
            't' => DocumentTemplate::bilingualLabels(DocumentTemplate::KEY_EMPLOYEE_CONTRACT_TERMINATION, [
                'employer' => 'Darbdavys',
                'company_fallback' => 'Įmonė',
                'company_id' => 'Įmonės kodas',
                'employee' => 'Darbuotojas',
                'full_name' => 'Vardas, pavardė',
                'position' => 'Pareigos',
                'personal_email' => 'Asmeninis el. paštas',
                'phone' => 'Telefonas',
                'address' => 'Gyvenamoji vieta',
                'sign_date' => 'Pasirašymo data',
                'effective_from' => 'Įsigaliojimo data',
                'generated' => 'Sugeneruota',
                'title' => 'Darbo sutarties nutraukimo sutartis',
                'contract' => 'Sutartis',
                'terminated_contract' => 'Nutraukiama sutartis',
                'valid_to_previous' => 'Galioja iki (ankstesnė)',
                'open_ended' => 'neterminuota',
                'termination_date' => 'Nutraukimo data',
                'unused_leave' => 'Nepanaudotos kasmetinės atostogos',
                'accrued' => 'sukaupta',
                'used' => 'panaudota',
                'reason' => 'Priežastis',
                'footer' => 'Šis dokumentas paruoštas pasirašyti elektroniniu būdu per Dokobit. Visoms pasirinktoms šalims pasirašius, darbo sutartis baigiasi nutraukimo dieną, o darbuotojas pažymimas kaip neaktyvus.',
            ], [
                'employer' => 'Employer',
                'company_fallback' => 'Company',
                'company_id' => 'Company ID',
                'employee' => 'Employee',
                'full_name' => 'Full name',
                'position' => 'Position',
                'personal_email' => 'Personal email',
                'phone' => 'Phone',
                'address' => 'Residential address',
                'sign_date' => 'Sign date',
                'effective_from' => 'Effective from',
                'generated' => 'Generated',
                'title' => 'Employment contract termination agreement',
                'contract' => 'Contract',
                'terminated_contract' => 'Terminated contract',
                'valid_to_previous' => 'Valid to (previous)',
                'open_ended' => 'open-ended',
                'termination_date' => 'Termination date',
                'unused_leave' => 'Unused annual leave',
                'accrued' => 'accrued',
                'used' => 'used',
                'reason' => 'Reason',
                'footer' => 'This document is prepared for electronic signing via Dokobit. After all selected parties have signed, the employment contract ends on the termination date and the employee is marked inactive.',
            ]),
            'employeePosition' => $employee?->positionLabel(),
        ])
            ->setPaper('a4', 'portrait')
            ->output();
    }
}
