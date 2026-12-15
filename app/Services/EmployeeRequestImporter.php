<?php

namespace App\Services;

use App\Enums\EmployeeNpdType;
use App\Models\CompanyBankAccount;
use App\Models\Document;
use App\Models\Employee;
use Illuminate\Support\Carbon;

/**
 * Stores hiring, salary-payment and NPD requests, then applies the salary
 * account and NPD choice on the matching employee.
 */
final class EmployeeRequestImporter
{
    public const REQUEST_TYPE = 'Prašymas';

    public const STAFFING_TYPE = 'Etatų sąrašas';

    /**
     * @return list<array{
     *     file: string,
     *     type: string,
     *     name: string,
     *     date: string,
     *     kind?: string,
     *     employee?: array{0: string, 1: string},
     *     iban?: string,
     *     npd?: EmployeeNpdType,
     *     start?: string,
     *     address?: string
     * }>
     */
    public static function definitions(): array
    {
        return [
            [
                'file' => 'prasymas-priemimo-deividas-arman.doc',
                'type' => self::REQUEST_TYPE,
                'name' => 'Prašymas priimti į darbą — Deividas Arman',
                'date' => '2025-02-28',
                'kind' => 'employment',
                'employee' => ['Deividas', 'Arman'],
                'start' => '2025-03-03',
                'address' => 'Ringuvos g. 30-2, Šiauliai, Lietuva',
            ],
            [
                'file' => 'prasymas-priemimo-kristina-arman.doc',
                'type' => self::REQUEST_TYPE,
                'name' => 'Prašymas priimti į darbą — Kristina Arman',
                'date' => '2026-05-20',
                'kind' => 'employment',
                'employee' => ['Kristina', 'Arman'],
                'start' => '2026-05-20',
            ],
            [
                'file' => 'prasymas-priemimo-zaneta-jociene.doc',
                'type' => self::REQUEST_TYPE,
                'name' => 'Prašymas priimti į darbą — Žaneta Jocienė',
                'date' => '2026-05-08',
                'kind' => 'employment',
                'employee' => ['Žaneta', 'Jocienė'],
                'start' => '2026-05-09',
            ],
            [
                'file' => 'prasymas-priemimo-loreta-arman.doc',
                'type' => self::REQUEST_TYPE,
                'name' => 'Prašymas priimti į darbą — Loreta Arman',
                'date' => '2025-02-28',
                'kind' => 'employment',
                'employee' => ['Loreta', 'Arman'],
                'start' => '2025-03-03',
                'address' => 'Tilžės g. 171-54, Šiauliai, Lietuva',
            ],
            [
                'file' => 'prasymas-du-deividas-arman.docx',
                'type' => self::REQUEST_TYPE,
                'name' => 'Prašymas dėl darbo užmokesčio mokėjimo — Deividas Arman',
                'date' => '2025-03-03',
                'kind' => 'salary',
                'employee' => ['Deividas', 'Arman'],
                'iban' => 'LT697044060008216890',
            ],
            [
                'file' => 'prasymas-du-kristina-arman.docx',
                'type' => self::REQUEST_TYPE,
                'name' => 'Prašymas dėl darbo užmokesčio mokėjimo — Kristina Arman',
                'date' => '2026-05-20',
                'kind' => 'salary',
                'employee' => ['Kristina', 'Arman'],
                'iban' => 'LT227044000172642245',
            ],
            [
                'file' => 'prasymas-du-zaneta-jociene.docx',
                'type' => self::REQUEST_TYPE,
                'name' => 'Prašymas dėl darbo užmokesčio mokėjimo — Žaneta Jocienė',
                'date' => '2026-05-11',
                'kind' => 'salary',
                'employee' => ['Žaneta', 'Jocienė'],
                'iban' => 'LT937300010132953857',
            ],
            [
                'file' => 'prasymas-npd-deividas-arman.docx',
                'type' => self::REQUEST_TYPE,
                'name' => 'Prašymas dėl NPD dydžio — Deividas Arman',
                'date' => '2025-03-03',
                'kind' => 'npd',
                'employee' => ['Deividas', 'Arman'],
                'npd' => EmployeeNpdType::Standard,
            ],
            [
                'file' => 'prasymas-npd-kristina-arman.docx',
                'type' => self::REQUEST_TYPE,
                'name' => 'Prašymas dėl NPD dydžio — Kristina Arman',
                'date' => '2026-05-20',
                'kind' => 'npd',
                'employee' => ['Kristina', 'Arman'],
                'npd' => EmployeeNpdType::None,
            ],
            [
                'file' => 'prasymas-npd-zaneta-jociene.docx',
                'type' => self::REQUEST_TYPE,
                'name' => 'Prašymas dėl NPD dydžio — Žaneta Jocienė',
                'date' => '2026-05-11',
                'kind' => 'npd',
                'employee' => ['Žaneta', 'Jocienė'],
                'npd' => EmployeeNpdType::None,
            ],
            [
                'file' => 'etatu-sarasas-2026-05-20.doc',
                'type' => self::STAFFING_TYPE,
                'name' => 'Etatų sąrašas nuo 2026-05-20',
                'date' => '2026-05-20',
            ],
        ];
    }

    public static function import(): int
    {
        $directory = database_path('data/prasymai');
        $stored = 0;

        foreach (self::definitions() as $definition) {
            $document = LocalFileDocumentStore::store(
                $directory.DIRECTORY_SEPARATOR.$definition['file'],
                $definition['type'],
                $definition['name'],
                $definition['date'],
                $definition['file'],
            );
            $stored++;
            self::attach($document, $definition);
        }

        return $stored;
    }

    /**
     * @param  array{
     *     kind?: string,
     *     employee?: array{0: string, 1: string},
     *     iban?: string,
     *     npd?: EmployeeNpdType,
     *     start?: string,
     *     address?: string
     * }  $definition
     */
    private static function attach(Document $document, array $definition): void
    {
        $employeeName = $definition['employee'] ?? null;
        $kind = $definition['kind'] ?? null;
        if ($employeeName === null || $kind === null) {
            return;
        }

        $employee = Employee::query()
            ->where('name', $employeeName[0])
            ->where('surname', $employeeName[1])
            ->first();
        if ($employee === null) {
            return;
        }

        $employee->requestDocuments()->syncWithoutDetaching([
            $document->getKey() => ['kind' => $kind],
        ]);

        if ($kind === 'salary') {
            $next = CompanyBankAccount::normalizeIban($definition['iban'] ?? null);
            $current = CompanyBankAccount::normalizeIban($employee->bank_account);
            if ($next !== null && $current !== $next) {
                $employee->bank_account = trim(implode(' ', str_split($next, 4)));
            }
        }

        if ($kind === 'npd' && ($definition['npd'] ?? null) instanceof EmployeeNpdType) {
            $employee->npd_type = $definition['npd']->value;
        }

        if ($kind === 'employment') {
            if (blank($employee->contract_start_date) && filled($definition['start'] ?? null)) {
                $employee->contract_start_date = Carbon::parse($definition['start'])->toDateString();
            }
            if (blank($employee->address) && filled($definition['address'] ?? null)) {
                $employee->address = $definition['address'];
            }
        }

        if ($employee->isDirty()) {
            $employee->save();
        }
    }
}
