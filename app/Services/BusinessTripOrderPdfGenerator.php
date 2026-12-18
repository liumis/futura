<?php

namespace App\Services;

use App\Enums\BusinessTripRequestStatus;
use App\Models\BusinessTripDailyAllowance;
use App\Models\BusinessTripRequest;
use App\Models\CompanySetting;
use App\Models\DocumentTemplate;
use App\Models\Employee;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;

class BusinessTripOrderPdfGenerator
{
    public static function generate(BusinessTripRequest $trip): string
    {
        $trip->loadMissing(['employee', 'dailyAllowance', 'confirmedBy']);
        $company = CompanySetting::instance();
        $employeeModel = $trip->employee;
        $employee = $employeeModel instanceof Employee ? $employeeModel : null;
        $approver = $trip->confirmedBy instanceof User ? $trip->confirmedBy : null;
        $approverName = $approver instanceof User
            ? ($approver->fullName() ?: (string) $approver->email)
            : '';
        $allowance = $trip->dailyAllowance;
        $country = $allowance instanceof BusinessTripDailyAllowance
            ? $allowance->bilingualCountry()
            : (string) ($trip->country_name ?? '');
        $status = $trip->status instanceof BusinessTripRequestStatus
            ? $trip->status
            : BusinessTripRequestStatus::tryFrom((string) $trip->status);

        $amount = number_format((float) $trip->amount, 2, ',', ' ');
        $rate = number_format((float) $trip->daily_rate, 2, ',', ' ');
        $units = rtrim(rtrim(number_format((float) $trip->payable_units, 2, ',', ' '), '0'), ',');

        return Pdf::loadView('pdf.business-trip-order', [
            'orderNumber' => $trip->getKey().'/K',
            'companyName' => filled($company->company_name) ? (string) $company->company_name : 'Darbdavys',
            'companyId' => (string) ($company->company_id ?? ''),
            'companyVat' => (string) ($company->company_vat ?? ''),
            'orderDate' => self::dateLabel($trip->date_from, now()->format('Y-m-d')),
            'employeeName' => $employee?->fullName() ?: '—',
            'employeePosition' => $employee?->positionLabel() ?: '',
            'country' => $country !== '' ? $country : '—',
            'dateFrom' => self::dateLabel($trip->date_from, '—'),
            'dateTo' => self::dateLabel($trip->date_to, '—'),
            'calendarDays' => (int) ($trip->calendar_days ?? 0),
            'payableUnits' => $units !== '' ? $units : '0',
            'dailyRate' => $rate,
            'amount' => $amount,
            'purpose' => trim((string) ($trip->purpose ?? '')),
            'conditions' => trim((string) ($trip->comment ?? '')),
            'approverName' => $approverName !== '' ? $approverName : '—',
            'confirmed' => $status === BusinessTripRequestStatus::Confirmed,
            't' => DocumentTemplate::bilingualLabels(DocumentTemplate::KEY_BUSINESS_TRIP_ORDER, [
                'title' => 'Įsakymas',
                'subtitle' => 'Dėl komandiruotės ir komandiruotpinigių išmokėjimo',
                'company_code' => 'Įm. kodas',
                'vat' => 'PVM',
                'date' => 'Data',
                'persons' => 'Komandiruojami asmenys',
                'person' => 'Vardas, pavardė / Pareigos',
                'purpose' => 'Komandiruotės tikslas',
                'destination' => 'Komandiruotės vieta',
                'duration' => 'Terminas',
                'from' => 'Nuo',
                'to' => 'Iki',
                'days' => 'Dienų sk.',
                'allowance' => 'Komandiruotpinigiai (dienpinigiai)',
                'country' => 'Šalis',
                'rate' => 'Norma EUR/d.',
                'units' => 'Dienų sk.',
                'total' => 'Iš viso',
                'employee' => 'Asmuo',
                'conditions' => 'Kitos sąlygos (jei taikoma)',
                'default_conditions' => 'Apmokėti visas pagrįstas išlaidas pagal pateiktus dokumentus',
                'acknowledged' => 'Su įsakymu susipažinau',
                'signatures' => 'Parašai',
                'director' => 'Direktorius',
                'signature' => 'parašas',
                'not_confirmed' => 'Nepatvirtinta',
                'confirmed' => 'Patvirtinta',
            ], [
                'title' => 'Order',
                'subtitle' => 'On business trip and payment of travel allowances (daily allowances)',
                'company_code' => 'Company code',
                'vat' => 'VAT',
                'date' => 'Date',
                'persons' => 'Persons on business trip',
                'person' => 'Name, surname / Position',
                'purpose' => 'Purpose of business trip',
                'destination' => 'Destination',
                'duration' => 'Duration',
                'from' => 'From',
                'to' => 'To',
                'days' => 'Days',
                'allowance' => 'Daily allowances',
                'country' => 'Country',
                'rate' => 'Rate EUR/day',
                'units' => 'Days',
                'total' => 'Total',
                'employee' => 'Employee',
                'conditions' => 'Other conditions (if applicable)',
                'default_conditions' => 'All reasonable expenses reimbursed per receipts',
                'acknowledged' => 'Acknowledged by',
                'signatures' => 'Signatures',
                'director' => 'Director',
                'signature' => 'signature',
                'not_confirmed' => 'Not confirmed',
                'confirmed' => 'Confirmed',
            ]),
        ])
            ->setPaper('a4', 'portrait')
            ->output();
    }

    private static function dateLabel(mixed $value, string $empty): string
    {
        if ($value instanceof Carbon) {
            return $value->format('Y-m-d');
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value)->format('Y-m-d');
        }

        return $empty;
    }
}
