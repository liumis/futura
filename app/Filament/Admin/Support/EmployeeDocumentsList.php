<?php

namespace App\Filament\Admin\Support;

use App\Models\BusinessTripRequest;
use App\Models\Document;
use App\Models\Employee;
use App\Models\EmployeeChild;
use App\Models\EmployeeContract;
use App\Models\EmployeeContractSigning;
use App\Models\EmployeeMonthlyPayment;
use App\Models\LeaveRequest;
use DateTimeInterface;
use Illuminate\Support\Collection;

final class EmployeeDocumentsList
{
    /**
     * @return list<array{
     *     document_id: int,
     *     type_label: string,
     *     date: string,
     *     name: string,
     *     url: ?string
     * }>
     */
    public static function rowsFor(Employee $employee): array
    {
        $employee->loadMissing([
            'requestDocuments',
            'children.birthCertificateDocument',
            'employeeContracts.document',
            'employeeContracts.terminationDocument',
            'employeeContracts.signings.document',
            'leaveRequests.document',
            'leaveRequests.orderDocument',
            'monthlyPayments.payslipDocument',
            'monthlyPayments.payslipEnDocument',
            'monthlyPayments.bonusOrderDocument',
            'monthlyPayments.shareholderDecisionDocument',
            'businessTripRequests.documents',
        ]);

        /** @var Collection<int, array{document_id: int, type_label: string, date: string, sort: string, name: string, url: ?string}> $rows */
        $rows = collect();
        $seen = [];

        foreach ($employee->requestDocuments as $document) {
            if (! $document instanceof Document) {
                continue;
            }

            $kind = (string) ($document->pivot?->getAttribute('kind') ?? '');
            self::add($rows, $seen, $document, match ($kind) {
                'employment' => 'Hiring request',
                'salary' => 'Salary request',
                'npd' => 'NPD request',
                default => 'Request',
            });
        }

        foreach ($employee->employeeContracts as $contract) {
            if (! $contract instanceof EmployeeContract) {
                continue;
            }

            self::add($rows, $seen, self::documentOrNull($contract->document), 'Contract');
            self::add($rows, $seen, self::documentOrNull($contract->terminationDocument), 'Termination');

            foreach ($contract->signings as $signing) {
                if ($signing instanceof EmployeeContractSigning) {
                    self::add($rows, $seen, self::documentOrNull($signing->document), 'Signed contract');
                }
            }
        }

        foreach ($employee->leaveRequests as $leave) {
            if (! $leave instanceof LeaveRequest) {
                continue;
            }

            self::add($rows, $seen, self::documentOrNull($leave->document), 'Leave request');
            self::add($rows, $seen, self::documentOrNull($leave->orderDocument), 'Leave order');
        }

        foreach ($employee->monthlyPayments as $payment) {
            if (! $payment instanceof EmployeeMonthlyPayment) {
                continue;
            }

            self::add($rows, $seen, self::documentOrNull($payment->payslipDocument), 'Payslip');
            self::add($rows, $seen, self::documentOrNull($payment->payslipEnDocument), 'Payslip (EN)');
            self::add($rows, $seen, self::documentOrNull($payment->bonusOrderDocument), 'Bonus order');
            self::add($rows, $seen, self::documentOrNull($payment->shareholderDecisionDocument), 'Shareholder decision');
        }

        foreach ($employee->businessTripRequests as $trip) {
            if (! $trip instanceof BusinessTripRequest) {
                continue;
            }

            foreach ($trip->documents as $document) {
                if ($document instanceof Document) {
                    self::add($rows, $seen, $document, 'Business trip');
                }
            }
        }

        foreach ($employee->children as $child) {
            if (! $child instanceof EmployeeChild) {
                continue;
            }

            self::add($rows, $seen, self::documentOrNull($child->birthCertificateDocument), 'Birth certificate');
        }

        return $rows
            ->sort(function (array $left, array $right): int {
                $leftEmpty = $left['sort'] === '';
                $rightEmpty = $right['sort'] === '';
                if ($leftEmpty !== $rightEmpty) {
                    return $leftEmpty <=> $rightEmpty;
                }

                $byDate = strcmp($right['sort'], $left['sort']);

                return $byDate !== 0 ? $byDate : strcmp($left['name'], $right['name']);
            })
            ->map(fn (array $row): array => [
                'document_id' => $row['document_id'],
                'type_label' => $row['type_label'],
                'date' => $row['date'],
                'name' => $row['name'],
                'url' => $row['url'],
            ])
            ->values()
            ->all();
    }

    private static function documentOrNull(mixed $document): ?Document
    {
        return $document instanceof Document ? $document : null;
    }

    /**
     * @param  Collection<int, array{document_id: int, type_label: string, date: string, sort: string, name: string, url: ?string}>  $rows
     * @param  array<int, true>  $seen
     */
    private static function add(Collection $rows, array &$seen, ?Document $document, string $typeLabel): void
    {
        if (! $document instanceof Document) {
            return;
        }

        $id = (int) $document->getKey();
        if (isset($seen[$id])) {
            return;
        }

        $seen[$id] = true;
        $date = $document->document_date instanceof DateTimeInterface
            ? $document->document_date->format('Y-m-d')
            : '';

        $rows->push([
            'document_id' => $id,
            'type_label' => $typeLabel,
            'date' => $date !== '' ? $date : '—',
            'sort' => $date,
            'name' => (string) ($document->name ?: 'Document'),
            'url' => $document->displayFileUrl(),
        ]);
    }
}
