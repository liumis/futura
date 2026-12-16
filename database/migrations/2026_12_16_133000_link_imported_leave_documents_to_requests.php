<?php

use App\Models\Document;
use App\Models\Employee;
use App\Models\LeaveRequest;
use Illuminate\Database\Migrations\Migration;

/**
 * Import migrations stored SharePoint/local files as Documents but did not set
 * leave_requests.document_id — so Prašymas stayed empty in the leave list.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->linkSickCertificates();
        $this->linkAnnualLeaveCertificates();
    }

    public function down(): void
    {
        // Links are kept; imports are not recreated.
    }

    private function linkSickCertificates(): void
    {
        $employee = Employee::query()->where('name', 'Kristina')->where('surname', 'Arman')->first();
        if ($employee === null) {
            return;
        }

        $pairs = [
            ['2026-10-06', '2026-10-09', 'NP-SD2 Kristina Arman 2026-10-06–2026-10-09'],
            ['2026-10-10', '2026-10-13', 'NP-SD2 Kristina Arman 2026-10-10–2026-10-13'],
        ];

        foreach ($pairs as [$from, $to, $documentName]) {
            $document = Document::query()->where('name', $documentName)->first();
            if ($document === null) {
                continue;
            }

            LeaveRequest::query()
                ->where('employee_id', $employee->getKey())
                ->whereDate('date_from', $from)
                ->whereDate('date_to', $to)
                ->whereNull('document_id')
                ->update(['document_id' => $document->getKey()]);
        }
    }

    private function linkAnnualLeaveCertificates(): void
    {
        $certificates = [
            ['Deividas', 'Arman', 'Atostogų buhalterinės pažymos 2026 — Deividas Arman'],
            ['Žaneta', 'Jocienė', 'Atostogų buhalterinės pažymos 2026 — Žaneta Jocienė'],
            ['Kristina', 'Arman', 'Atostogų buhalterinės pažymos 2026 — Kristina Arman'],
        ];

        foreach ($certificates as [$name, $surname, $documentName]) {
            $employee = Employee::query()->where('name', $name)->where('surname', $surname)->first();
            $document = Document::query()->where('name', $documentName)->first();
            if ($employee === null || $document === null) {
                continue;
            }

            LeaveRequest::query()
                ->where('employee_id', $employee->getKey())
                ->whereNull('document_id')
                ->where('comment', 'like', 'Importuota iš atostogų registro%')
                ->update(['document_id' => $document->getKey()]);
        }
    }
};
