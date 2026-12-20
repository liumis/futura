<?php

namespace App\Services;

use App\Enums\DocumentSignatureMark;
use App\Enums\DocumentStatus;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Carbon;
use RuntimeException;

final class DocumentStatusService
{
    public static function apply(
        Document $document,
        DocumentStatus $status,
        ?Carbon $changedAt = null,
        ?string $approvingPersons = null,
        ?User $actor = null,
        ?array $approvingPersonIds = null,
    ): Document {
        $actor ??= auth()->user();
        $changedAt ??= now();
        $previousStatus = $document->registryStatus();

        if ($document->isLocked() && ! ($actor instanceof User && $actor->isAdmin())) {
            throw new RuntimeException('Approved documents can only be reopened by an administrator.');
        }

        if ($approvingPersonIds !== null && ! $document->approvingPersonsAreLocked()) {
            $document->syncApprovingPersons($approvingPersonIds);
            $document->refresh();
        }

        $persons = $approvingPersonIds !== null
            ? trim((string) $document->approving_persons)
            : ($approvingPersons !== null
                ? trim($approvingPersons)
                : trim((string) $document->approving_persons));

        if ($persons === '' && $approvingPersonIds === null) {
            $persons = implode(', ', $document->completedApproverLabels());
        }

        $ids = $approvingPersonIds !== null
            ? $document->approvingPersonIds()
            : ($document->approvingPersonIds() !== []
                ? $document->approvingPersonIds()
                : $document->resolvedApprovingPersonIds());

        $payload = [
            'status' => $status->value,
            'status_changed_at' => $changedAt,
            'approving_persons' => $persons !== '' ? $persons : null,
            'approving_person_ids' => $ids !== [] ? $ids : null,
        ];

        if ($status === DocumentStatus::Approved) {
            if (! $document->isApproved()) {
                if (! $actor instanceof User) {
                    throw new RuntimeException('You must be signed in to approve a document.');
                }

                DocumentApprover::approve(
                    $document,
                    $actor,
                    (string) request()->ip(),
                    (string) request()->userAgent(),
                );
                $document->refresh();
            }

            $payload['flag_approved'] = true;
            $payload['approval_date'] = $document->approval_date ?: $changedAt;
            $payload['user_approved_id'] = $document->user_approved_id ?: $actor?->getKey();
        } elseif ($status === DocumentStatus::ApprovedOutside) {
            $payload['flag_approved'] = true;
            $payload['approval_date'] = $changedAt;
            $payload['user_approved_id'] = $document->user_approved_id ?: $actor?->getKey();
            $payload['approved_file_path'] = $document->approved_file_path ?: $document->file_path;
        } else {
            if ($document->isApproved()) {
                $payload['flag_approved'] = false;
                $payload['user_approved_id'] = null;
                $payload['approval_date'] = null;
            }
        }

        if ($status === DocumentStatus::Signed) {
            $payload['signature_mark'] = DocumentSignatureMark::Electronic->value;
        } elseif ($status === DocumentStatus::PaperSigned) {
            $payload['signature_mark'] = DocumentSignatureMark::Physical->value;
        } elseif (
            ! $document->hasCompletedSignature()
            && (
                in_array($previousStatus, [DocumentStatus::Signed, DocumentStatus::PaperSigned], true)
                || ($previousStatus->locksDocument() && ! $status->locksDocument())
            )
        ) {
            $storedMark = DocumentSignatureMark::tryFrom((string) $document->signature_mark);
            if ($storedMark === DocumentSignatureMark::Physical || $storedMark === DocumentSignatureMark::Electronic) {
                $payload['signature_mark'] = DocumentSignatureMark::Unsigned->value;
            }
        }

        $document->forceFill($payload)->save();

        return $document->fresh(['approvedBy', 'approvers']) ?? $document;
    }

    public static function syncApproved(Document $document, ?Carbon $changedAt = null): void
    {
        if (! $document->isApproved()) {
            return;
        }

        if ($document->registryStatus() === DocumentStatus::ApprovedOutside) {
            return;
        }

        $ids = $document->approvingPersonIds();
        $persons = trim((string) $document->approving_persons);
        if ($ids === [] && $persons === '') {
            $document->loadMissing(['approvedBy', 'approvers']);
            $ids = $document->resolvedApprovingPersonIds();
            $approver = $document->approvedBy;
            if ($ids === [] && $approver instanceof User) {
                $ids = [(int) $approver->getKey()];
            }
            if ($approver instanceof User) {
                $persons = trim($approver->displayName());
            }
        }

        $document->forceFill([
            'status' => DocumentStatus::Approved->value,
            'status_changed_at' => $changedAt ?? $document->approval_date ?? now(),
            'approving_persons' => $persons !== '' ? $persons : $document->approving_persons,
            'approving_person_ids' => $ids !== [] ? $ids : $document->approving_person_ids,
        ])->saveQuietly();
    }
}
