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
    ): Document {
        $actor ??= auth()->user();
        $changedAt ??= now();

        if ($document->isLocked() && ! ($actor instanceof User && $actor->isAdmin())) {
            throw new RuntimeException('Approved documents can only be reopened by an administrator.');
        }

        $persons = $approvingPersons !== null
            ? trim($approvingPersons)
            : trim((string) $document->approving_persons);

        if ($persons === '') {
            $persons = implode(', ', $document->completedApproverLabels());
        }

        $payload = [
            'status' => $status->value,
            'status_changed_at' => $changedAt,
            'approving_persons' => $persons !== '' ? $persons : null,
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
        }

        $document->forceFill($payload)->save();

        return $document->fresh(['approvedBy', 'approvers']) ?? $document;
    }

    public static function syncApproved(Document $document, ?Carbon $changedAt = null): void
    {
        if (! $document->isApproved()) {
            return;
        }

        $status = DocumentStatus::tryFrom((string) $document->status);
        if ($status === DocumentStatus::ApprovedOutside) {
            return;
        }

        $persons = trim((string) $document->approving_persons);
        if ($persons === '') {
            $document->loadMissing('approvedBy');
            $approver = $document->approvedBy;
            if ($approver instanceof User) {
                $persons = trim($approver->fullName() ?: (string) $approver->email);
            }
        }

        $document->forceFill([
            'status' => DocumentStatus::Approved->value,
            'status_changed_at' => $changedAt ?? $document->approval_date ?? now(),
            'approving_persons' => $persons !== '' ? $persons : $document->approving_persons,
        ])->saveQuietly();
    }
}
