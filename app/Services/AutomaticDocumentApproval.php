<?php

namespace App\Services;

use App\Models\BankStatementImport;
use App\Models\DocumentType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Imported files and bank-statement copies were stored with an approved flag
 * even though nobody confirmed them. Real approvals keep confirmed_ip.
 */
final class AutomaticDocumentApproval
{
    public static function clear(): int
    {
        if (! Schema::hasTable('documents')) {
            return 0;
        }

        $bankTypeId = DocumentType::query()
            ->where('name', BankStatementDocumentGenerator::DOCUMENT_TYPE_NAME)
            ->value('id');
        $bankDocumentIds = Schema::hasColumn('bank_statement_imports', 'document_id')
            ? BankStatementImport::query()->whereNotNull('document_id')->pluck('document_id')->all()
            : [];

        return DB::table('documents')
            ->where('flag_approved', true)
            ->whereNull('confirmed_ip')
            ->where(function ($query) use ($bankTypeId, $bankDocumentIds): void {
                $query->whereIn('name', self::importedDocumentNames())
                    ->orWhere('file_path', 'like', 'documents/imports/%');

                if ($bankTypeId !== null) {
                    $query->orWhere('document_type_id', $bankTypeId);
                }

                if ($bankDocumentIds !== []) {
                    $query->orWhereIn('id', $bankDocumentIds);
                }
            })
            ->update([
                'flag_approved' => false,
                'user_approved_id' => null,
                'approval_date' => null,
            ]);
    }

    /**
     * @return list<string>
     */
    public static function importedDocumentNames(): array
    {
        $names = [
            'Nuolatiniai darbo grafikai — Futura',
            'Darbuotojų atostogų registras (2026-12-14)',
            'Atostogų buhalterinės pažymos 2026 — Deividas Arman',
            'Atostogų buhalterinės pažymos 2026 — Žaneta Jocienė',
            'Atostogų buhalterinės pažymos 2026 — Kristina Arman',
            'NP-SD2 Kristina Arman 2026-10-06–2026-10-09',
            'NP-SD2 Kristina Arman 2026-10-10–2026-10-13',
            'Balansas 2026-03-31',
        ];

        foreach (['09', '10', '11'] as $month) {
            $names[] = 'DU žiniaraštis 2026-'.$month.' (Excel, LT)';
            $names[] = 'Payroll accrual sheet 2026-'.$month.' (Excel, EN)';
        }

        foreach (EmployeeRequestImporter::definitions() as $definition) {
            $names[] = $definition['name'];
        }

        return $names;
    }
}
