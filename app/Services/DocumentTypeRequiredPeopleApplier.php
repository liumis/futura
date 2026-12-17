<?php

namespace App\Services;

use App\Enums\DocumentTypeRequiredSigner;
use App\Enums\DocumentTypeWorkflowMode;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * When a document is saved with a type that has Workflow + People,
 * automatically require those roles as approvers (confirm) or Dokobit signers.
 */
final class DocumentTypeRequiredPeopleApplier
{
    private static bool $suppress = false;

    public static function withoutApplying(callable $callback): mixed
    {
        $previous = self::$suppress;
        self::$suppress = true;

        try {
            return $callback();
        } finally {
            self::$suppress = $previous;
        }
    }

    public static function applyIfNeeded(Document $document, ?User $actor = null): bool
    {
        if (self::$suppress) {
            return false;
        }

        $document->loadMissing(['documentType', 'uploadedBy', 'approvers', 'documentSigning']);

        $type = $document->documentType;
        if (! $type instanceof DocumentType || ! $type->requiresAssignedPeople()) {
            return false;
        }

        if ($type->requiredSignerEnums() === []) {
            return false;
        }

        if ($document->isApproved() || $document->hasCompletedSignature()) {
            return false;
        }

        if ($document->paymentReport !== null || $document->dividendPaymentReport !== null) {
            return false;
        }

        if ($document->approvers()->exists() || $document->awaitsDokobitSignature()) {
            return false;
        }

        if (! DocumentBinaryStore::hasFile($document)) {
            return false;
        }

        $userIds = self::resolveUserIds($document, $type);
        if ($userIds === []) {
            Log::info('Document type required people could not be resolved', [
                'document_id' => $document->getKey(),
                'document_type_id' => $type->getKey(),
                'roles' => array_map(
                    fn (DocumentTypeRequiredSigner $signer): string => $signer->value,
                    $type->requiredSignerEnums(),
                ),
            ]);

            return false;
        }

        $actor ??= $document->uploadedBy instanceof User
            ? $document->uploadedBy
            : auth()->user();

        if (! $actor instanceof User) {
            $actor = User::query()->orderBy('id')->first();
        }

        if (! $actor instanceof User) {
            return false;
        }

        $mode = $type->workflowMode();

        try {
            if ($mode === DocumentTypeWorkflowMode::Signature) {
                try {
                    $document = DocumentPdfEnsure::ensure($document->fresh(['documentType', 'uploadedBy']));
                } catch (Throwable $exception) {
                    Log::info('Could not ensure PDF before auto signature workflow', [
                        'document_id' => $document->getKey(),
                        'message' => $exception->getMessage(),
                    ]);
                }
            }

            if ($mode === DocumentTypeWorkflowMode::Signature && self::canStartDokobit($document)) {
                DocumentWorkflow::start(
                    $document,
                    $actor,
                    approverUserIds: [],
                    signerUserIds: $userIds,
                );
            } else {
                DocumentWorkflow::start(
                    $document,
                    $actor,
                    approverUserIds: $userIds,
                    signerUserIds: [],
                );
            }

            return true;
        } catch (Throwable $exception) {
            Log::warning('Could not auto-apply document type required people', [
                'document_id' => $document->getKey(),
                'document_type_id' => $type->getKey(),
                'mode' => $mode->value,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @return list<int>
     */
    public static function resolveUserIds(Document $document, DocumentType $type): array
    {
        $ids = [];

        foreach ($type->requiredSignerEnums() as $signer) {
            foreach (self::usersForRole($document, $signer) as $user) {
                $ids[(int) $user->getKey()] = (int) $user->getKey();
            }
        }

        return array_values($ids);
    }

    /**
     * @return list<User>
     */
    public static function usersForRole(Document $document, DocumentTypeRequiredSigner $role): array
    {
        return match ($role) {
            DocumentTypeRequiredSigner::Employee => self::documentAuthorUsers($document),
            DocumentTypeRequiredSigner::Accountant => self::usersWithRole(User::ROLE_ACCOUNTANT),
            DocumentTypeRequiredSigner::Manager => self::managerUsers(),
        };
    }

    /**
     * @return list<User>
     */
    private static function documentAuthorUsers(Document $document): array
    {
        $document->loadMissing('uploadedBy');
        $uploader = $document->uploadedBy;

        if ($uploader instanceof User && ! $uploader->hasRole(User::ROLE_CUSTOMER)) {
            return [$uploader];
        }

        return [];
    }

    /**
     * @return list<User>
     */
    private static function usersWithRole(string $role): array
    {
        return User::query()
            ->role($role)
            ->where('is_active', true)
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', User::ROLE_CUSTOMER))
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Prefer general-manager employees with login; fall back to manager role users.
     *
     * @return list<User>
     */
    private static function managerUsers(): array
    {
        $fromEmployees = Employee::query()
            ->where('is_general_manager', true)
            ->whereNotNull('user_id')
            ->with('user')
            ->get()
            ->pluck('user')
            ->filter(fn ($user): bool => $user instanceof User && (bool) ($user->is_active ?? true))
            ->unique('id')
            ->values()
            ->all();

        if ($fromEmployees !== []) {
            return $fromEmployees;
        }

        return self::usersWithRole(User::ROLE_MANAGER);
    }

    private static function canStartDokobit(Document $document): bool
    {
        if (! DocumentBinaryStore::hasFile($document)) {
            return false;
        }

        try {
            $fileName = DocumentBinaryStore::downloadFileName($document);
            $extension = strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION));

            if ($extension === 'pdf') {
                return true;
            }

            $binary = DocumentBinaryStore::getBinary($document);

            return str_starts_with($binary, '%PDF');
        } catch (Throwable) {
            return false;
        }
    }
}
