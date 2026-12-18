<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Support\Money;
use Barryvdh\DomPDF\Facade\Pdf;

class EmployeeContractPdfGenerator
{
    public static function generate(EmployeeContract $contract): string
    {
        $contract->loadMissing('employee');
        $employee = $contract->employee instanceof Employee ? $contract->employee : null;

        ActivityLogger::logReportDownloaded('Employee contract PDF', 'pdf', $contract, [
            'employee' => $employee?->fullName(),
            'contract_id' => $contract->getKey(),
        ]);

        return Pdf::loadView('pdf.employee-contract', [
            'contract' => $contract,
            'employee' => $employee,
            'employeePosition' => $employee?->positionLabel(),
            'company' => CompanySetting::instance(),
            't' => DocumentTemplate::bilingualLabels(DocumentTemplate::KEY_EMPLOYEE_CONTRACT, [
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
                'title' => 'Darbo sutartis',
                'status' => 'Būsena',
                'terms' => 'Sutarties sąlygos',
                'valid_to' => 'Galioja iki',
                'base_salary' => 'Bazinis atlyginimas',
                'default_bonus' => 'Numatytasis priedas',
                'state_percentage' => 'Valstybinis procentas',
                'footer' => 'Šis dokumentas paruoštas pasirašyti elektroniniu būdu per Dokobit. Pasirinktų šalių parašai bus pridėti sėkmingai pasirašius.',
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
                'title' => 'Employment contract',
                'status' => 'Status',
                'terms' => 'Contract terms',
                'valid_to' => 'Valid to',
                'base_salary' => 'Base salary',
                'default_bonus' => 'Default bonus',
                'state_percentage' => 'State percentage',
                'footer' => 'This document is prepared for electronic signing via Dokobit. Signatures of the selected parties will be appended after successful signing.',
            ]),
            'baseSalary' => Money::format((float) $contract->base_salary),
            'defaultBonus' => $contract->default_bonus !== null
                ? Money::format((float) $contract->default_bonus)
                : null,
        ])
            ->setPaper('a4', 'portrait')
            ->output();
    }
}
