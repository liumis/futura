<?php

namespace App\Services\BankStatements;

use App\Models\BankStatementImport;
use App\Models\CompanyBankAccount;
use App\Models\Document;
use App\Services\SharepointBankStatementUploader;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Removes bank statement imports whose statement IBAN is not a My Company account,
 * including linked Documents and SharePoint files.
 */
final class BankStatementForeignImportCleaner
{
    /**
     * @return Collection<int, BankStatementImport>
     */
    public static function foreignImports(): Collection
    {
        $own = CompanyBankAccount::ownAccountIdentifierMap();
        if ($own === []) {
            return collect();
        }

        return BankStatementImport::query()
            ->whereNotNull('account_iban')
            ->where('account_iban', '!=', '')
            ->with(['document', 'transactions'])
            ->orderBy('id')
            ->get()
            ->filter(fn (BankStatementImport $import): bool => ! CompanyBankAccount::isOwnAccountIdentifier($import->account_iban))
            ->values();
    }

    public static function count(): int
    {
        return self::foreignImports()->count();
    }

    /**
     * @return array{imports: int, transactions: int, documents: int, sharepoint: int}
     */
    public static function deleteAll(): array
    {
        $imports = self::foreignImports();
        $stats = [
            'imports' => 0,
            'transactions' => 0,
            'documents' => 0,
            'sharepoint' => 0,
        ];

        foreach ($imports as $import) {
            $result = self::deleteImport($import);
            $stats['imports']++;
            $stats['transactions'] += $result['transactions'];
            $stats['documents'] += $result['documents'];
            $stats['sharepoint'] += $result['sharepoint'];
        }

        return $stats;
    }

    /**
     * @return array{transactions: int, documents: int, sharepoint: int}
     */
    public static function deleteImport(BankStatementImport $import): array
    {
        $import->loadMissing(['document', 'transactions']);
        $transactionCount = $import->transactions->count();
        $documentsDeleted = 0;
        $sharepointDeleted = 0;

        return DB::transaction(function () use ($import, $transactionCount, &$documentsDeleted, &$sharepointDeleted): array {
            $document = $import->document;

            if ($document instanceof Document) {
                try {
                    // forceDelete clears import SharePoint fields and removes the remote file.
                    $document->forceDelete();
                    $documentsDeleted = 1;
                    $sharepointDeleted = 1;
                } catch (Throwable $exception) {
                    Log::warning('Foreign bank statement document delete failed', [
                        'import_id' => $import->getKey(),
                        'document_id' => $document->getKey(),
                        'message' => $exception->getMessage(),
                    ]);

                    throw $exception;
                }
            } elseif ($import->hasSharepointLink()) {
                $sharepointDeleted = SharepointBankStatementUploader::deleteRemoteForImport($import) ? 1 : 0;
            }

            $import->refresh();
            $import->delete();

            return [
                'transactions' => $transactionCount,
                'documents' => $documentsDeleted,
                'sharepoint' => $sharepointDeleted,
            ];
        });
    }
}
