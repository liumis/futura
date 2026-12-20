<?php

namespace App\Filament\Admin\Resources\Documents\Pages;

use App\Enums\DocumentSignatureMark;
use App\Enums\DocumentStatus;
use App\Filament\Admin\Concerns\CreatesBrandedDocumentPdf;
use App\Filament\Admin\Concerns\HasDokobitSigningModal;
use App\Filament\Admin\Concerns\SelectsApprovingPersonsAfterStatus;
use App\Filament\Admin\Concerns\ShowsRelatedDocuments;
use App\Filament\Admin\Concerns\UploadsDocumentToSharepoint;
use App\Filament\Admin\Resources\Documents\DocumentApprovalForm;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Filament\Admin\Resources\Documents\DocumentSignAction;
use App\Filament\Admin\Resources\Pages\EditRecord;
use App\Filament\Admin\Support\DocumentConfirmationActions;
use App\Models\Document;
use App\Models\User;
use App\Services\DocumentConfirmationService;
use App\Services\DocumentTypeRequiredPeopleApplier;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use RuntimeException;

class EditDocument extends EditRecord
{
    use CreatesBrandedDocumentPdf;
    use HasDokobitSigningModal;
    use SelectsApprovingPersonsAfterStatus;
    use ShowsRelatedDocuments;
    use UploadsDocumentToSharepoint;

    protected static string $resource = DocumentResource::class;

    protected bool $sharepointFileWasUploaded = false;

    /**
     * @var list<string>
     */
    protected array $pendingLocalUploads = [];

    /**
     * @var array{
     *     approver_user_ids: list<int>,
     *     signer_user_ids: list<int>,
     *     external_invitees: list<array{name?: string, surname?: string, email?: string}>
     * }
     */
    protected array $pendingWorkflow = [
        DocumentApprovalForm::APPROVER_IDS => [],
        DocumentApprovalForm::SIGNER_IDS => [],
        DocumentApprovalForm::EXTERNAL_INVITEES => [],
    ];

    protected bool $shouldApproveAfterSave = false;

    protected bool $shouldMarkAsSigned = false;

    protected bool $approvedDuringSave = false;

    protected ?DocumentStatus $pendingRegistryStatus = null;

    protected mixed $pendingStatusChangedAt = null;

    /**
     * @var list<int>|null
     */
    protected ?array $pendingApprovingPersonIds = null;

    protected ?DocumentStatus $statusBeforeSave = null;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (blank($data['signature_mark'] ?? null) && $this->record instanceof Document) {
            $mark = $this->record->signatureMark();
            if ($mark !== DocumentSignatureMark::Awaiting) {
                $data['signature_mark'] = $mark->value;
            }
        }

        if ($this->record instanceof Document) {
            $data['approving_person_ids'] = $this->record->resolvedApprovingPersonIds();
        }

        if (blank($data['uploaded_on'] ?? null)) {
            $data['uploaded_on'] = now()->toDateString();
        }

        return $data;
    }

    public function mount(int | string $record): void
    {
        parent::mount($record);

        $pendingId = session()->pull('select_approving_persons');
        if ($this->record instanceof Document && (int) $pendingId === (int) $this->record->getKey()) {
            $this->openApprovingPersonsPopup($this->record);
        }
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->statusBeforeSave = $this->record instanceof Document
            ? $this->record->registryStatus()
            : null;

        $data = $this->keepSignatureMark($data);

        if (DocumentResource::userCanEditDocumentDates() && blank($data['uploaded_on'] ?? null)) {
            $data['uploaded_on'] = now()->toDateString();
        }

        if (! DocumentResource::userCanEditDocumentDates()) {
            unset($data['document_date'], $data['uploaded_on']);
        }

        if ($this->record->isLocked()) {
            if (! DocumentResource::userCanEditDocumentDates()) {
                Notification::make()
                    ->title('Document is locked')
                    ->body('Approved documents cannot be edited.')
                    ->warning()
                    ->send();

                $this->halt();
            }

            $dates = array_intersect_key($data, array_flip([
                'document_date',
                'uploaded_on',
                'status',
                'status_changed_at',
                'approving_person_ids',
            ]));
            if ($dates !== [] && $this->record instanceof Document) {
                $status = DocumentStatus::tryFrom((string) ($dates['status'] ?? $this->record->registryStatus()->value));
                unset($dates['status'], $dates['status_changed_at'], $dates['approving_person_ids']);
                if ($dates !== []) {
                    $this->record->update($dates);
                }
                if ($status instanceof DocumentStatus) {
                    $fresh = $this->record->fresh();
                    DocumentResource::changeRegistryStatus(
                        $fresh instanceof Document ? $fresh : $this->record,
                        $status,
                        $data['status_changed_at'] ?? null,
                        null,
                        $this->record->approvingPersonsAreLocked()
                            ? null
                            : self::approvingPersonIdsFromForm($data),
                    );
                    $this->record->refresh();
                }
            }

            if ($this->record instanceof Document) {
                $this->record = DocumentResource::alignRegistryStatusWithSignature($this->record->fresh() ?? $this->record);
            }

            Notification::make()
                ->title('Document status saved')
                ->success()
                ->send();

            $this->openApprovingPersonsPopupIfStatusChanged();

            $this->halt();
        }

        $this->captureDocumentBodyPdf();
        $this->pendingLocalUploads = array_values(array_unique([
            ...$this->normalizeUploadedFilePaths($data['file_path'] ?? null),
            ...$this->generatedPdfPaths,
        ]));
        $this->sharepointFileWasUploaded = $this->pendingLocalUploads !== [];
        $this->pendingWorkflow = DocumentApprovalForm::extractFromFormData($data);

        try {
            DocumentApprovalForm::assertCanStartWithFiles(
                $this->pendingWorkflow,
                $this->pendingLocalUploads,
                $this->record,
                $this->shouldApproveAfterSave,
                $this->shouldMarkAsSigned,
            );
        } catch (RuntimeException $exception) {
            $this->shouldApproveAfterSave = false;
            $this->shouldMarkAsSigned = false;

            Notification::make()
                ->title('Cannot save')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            $this->halt();
        }

        // Keep the original author; only fill if missing.
        if (blank($this->record->user_uploaded_id)) {
            $data['user_uploaded_id'] = auth()->id();
        }

        unset($data['file_path']);

        $this->pendingRegistryStatus = DocumentStatus::tryFrom((string) ($data['status'] ?? ''))
            ?? ($this->record instanceof Document ? $this->record->registryStatus() : DocumentStatus::New);
        $this->pendingStatusChangedAt = $data['status_changed_at'] ?? null;

        if ($this->record instanceof Document && $this->record->approvingPersonsAreLocked()) {
            unset($data['approving_person_ids'], $data['approving_persons']);
            $this->pendingApprovingPersonIds = null;
        } else {
            $this->pendingApprovingPersonIds = self::approvingPersonIdsFromForm($data);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function keepSignatureMark(array $data): array
    {
        $mark = DocumentSignatureMark::tryFrom((string) ($data['signature_mark'] ?? ''));
        if (! $mark instanceof DocumentSignatureMark || $mark === DocumentSignatureMark::Awaiting) {
            unset($data['signature_mark']);

            return $data;
        }

        $data['signature_mark'] = $mark->value;

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->sharepointFileWasUploaded) {
            $this->uploadDocumentFilesToSharepoint(
                $this->record,
                $this->pendingLocalUploads,
            );
        }

        $this->sharepointFileWasUploaded = false;
        $this->pendingLocalUploads = [];
        $this->generatedPdfPaths = [];

        if ($this->record) {
            app(DocumentConfirmationService::class)
                ->enrollDocument($this->record->fresh(['documentType', 'confirmationUsers']));
        }

        if ($this->shouldMarkAsSigned && $this->record) {
            $this->shouldMarkAsSigned = false;
            $this->shouldApproveAfterSave = false;
            $this->record = DocumentApprovalForm::markUploadedAsSignedAfterSave($this->record);

            if ($this->record?->hasCompletedSignature()) {
                $this->approvedDuringSave = true;
            }

            $this->pendingWorkflow = [
                DocumentApprovalForm::APPROVER_IDS => [],
                DocumentApprovalForm::SIGNER_IDS => [],
                DocumentApprovalForm::EXTERNAL_INVITEES => [],
            ];
            $this->applyPendingRegistryStatus();
            if ($this->record instanceof Document) {
                $this->record = DocumentResource::alignRegistryStatusWithSignature($this->record->fresh() ?? $this->record);
            }
            $this->fillForm();
            $this->openApprovingPersonsPopupIfStatusChanged();

            return;
        }

        if (
            $this->record?->canStartApprovalOrSigningWorkflow()
            && DocumentApprovalForm::hasSelection($this->pendingWorkflow)
        ) {
            $result = DocumentApprovalForm::startAfterSave(
                $this->record,
                $this->pendingWorkflow,
                $this,
            );

            if ($result !== null) {
                $this->record = $result['document'];
            }

            $this->shouldApproveAfterSave = false;
            $this->pendingWorkflow = [
                DocumentApprovalForm::APPROVER_IDS => [],
                DocumentApprovalForm::SIGNER_IDS => [],
                DocumentApprovalForm::EXTERNAL_INVITEES => [],
            ];
            $this->applyPendingRegistryStatus();
            if ($this->record instanceof Document) {
                $this->record = DocumentResource::alignRegistryStatusWithSignature($this->record->fresh() ?? $this->record);
            }
            $this->fillForm();
            $this->openApprovingPersonsPopupIfStatusChanged();

            return;
        }

        if ($this->record instanceof Document) {
            $document = $this->record->fresh(['documentType', 'uploadedBy']);
            if ($document instanceof Document) {
                DocumentTypeRequiredPeopleApplier::applyIfNeeded(
                    $document,
                    auth()->user(),
                );
                $this->record->refresh();
            }
        }

        if ($this->shouldApproveAfterSave) {
            $this->shouldApproveAfterSave = false;

            if (DocumentResource::approveDocument($this->record->fresh(), notify: false)) {
                $this->approvedDuringSave = true;
            }

            $this->record->refresh();
            $this->fillForm();
        }

        $this->applyPendingRegistryStatus();

        if ($this->record instanceof Document) {
            $this->record = DocumentResource::alignRegistryStatusWithSignature($this->record->fresh() ?? $this->record);
        }

        $this->pendingWorkflow = [
            DocumentApprovalForm::APPROVER_IDS => [],
            DocumentApprovalForm::SIGNER_IDS => [],
            DocumentApprovalForm::EXTERNAL_INVITEES => [],
        ];

        $this->openApprovingPersonsPopupIfStatusChanged();
    }

    private function openApprovingPersonsPopupIfStatusChanged(): void
    {
        if (! $this->record instanceof Document || ! $this->statusBeforeSave instanceof DocumentStatus) {
            return;
        }

        $this->record->refresh();

        if (! DocumentResource::shouldAskApprovingPersons($this->statusBeforeSave, $this->record)) {
            return;
        }

        $this->openApprovingPersonsPopup($this->record);
    }

    private function applyPendingRegistryStatus(): void
    {
        if (! $this->record instanceof Document || ! $this->pendingRegistryStatus instanceof DocumentStatus) {
            return;
        }

        $status = $this->pendingRegistryStatus;
        $this->pendingRegistryStatus = null;

        if ($this->approvedDuringSave && in_array($status, [DocumentStatus::New, DocumentStatus::Approved], true)) {
            $this->record->refresh();

            return;
        }

        $document = $this->record->fresh() ?? $this->record;
        if ($document->isApproved() && ! $status->locksDocument()) {
            $actor = auth()->user();
            if (! ($actor instanceof User && $actor->isAdmin())) {
                $this->record = $document;

                return;
            }
        }

        try {
            $this->record = DocumentResource::changeRegistryStatus(
                $this->record->fresh() ?? $this->record,
                $status,
                $this->pendingStatusChangedAt,
                null,
                $this->pendingApprovingPersonIds,
            );
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Could not change status')
                ->body($exception->getMessage())
                ->danger()
                ->send();
            $this->record->refresh();
        }
    }

    public function saveAndApprove(): void
    {
        $this->shouldApproveAfterSave = true;

        $this->save();
    }

    protected function getSavedNotificationTitle(): ?string
    {
        if ($this->approvedDuringSave) {
            $this->approvedDuringSave = false;

            if ($this->record?->hasCompletedSignature()) {
                return 'Document saved and marked as signed';
            }

            return 'Document saved and approved';
        }

        return parent::getSavedNotificationTitle();
    }

    protected function getHeaderActions(): array
    {
        $actions = $this->insertSaveBeforeDelete($this->buildHeaderActions());
        $result = [];

        foreach ($actions as $action) {
            $result[] = $action;

            if ($action instanceof Action && $action->getName() === 'save') {
                $result[] = $this->makeSaveAndApproveAction();
            }
        }

        $result[] = Action::make('showRelatedDocuments')
            ->label(fn (): string => 'Related ('.($this->record instanceof Document ? $this->record->linkedDocumentsCount() : 0).')')
            ->icon('heroicon-o-link')
            ->color('gray')
            ->visible(fn (): bool => $this->record instanceof Document && $this->record->linkedDocumentsCount() > 0)
            ->action(function (): void {
                if ($this->record instanceof Document) {
                    $this->openRelatedDocuments((int) $this->record->getKey());
                }
            });

        return $result;
    }

    protected function makeSaveAndApproveAction(): Action
    {
        return Action::make('saveAndApprove')
            ->label('Save and approve')
            ->color('success')
            ->icon('heroicon-o-check-badge')
            ->requiresConfirmation()
            ->modalHeading('Save and approve')
            ->modalDescription(fn (): string => 'Save "'.$this->record->name.'" and approve it now? The document will be locked after approval. Do not select other approvers/signers for this action.')
            ->modalSubmitActionLabel('Save and approve')
            ->action('saveAndApprove')
            ->visible(fn (): bool => $this->canSaveAndApprove());
    }

    protected function canSaveAndApprove(): bool
    {
        if ($this->record?->trashed()) {
            return false;
        }

        return $this->record?->currentUserCanApprove() ?? false;
    }

    protected function buildHeaderActions(): array
    {
        return [
            DocumentConfirmationActions::configureConfirmReadActionForDocument(
                Action::make('confirmRead')
                    ->label('Confirm I have read this')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->color('warning')
                    ->visible(function (): bool {
                        $user = auth()->user();
                        if ($user === null || $this->record === null || ($this->record->trashed() ?? false)) {
                            return false;
                        }

                        return app(DocumentConfirmationService::class)
                            ->pendingForUser($user, $this->record) !== null;
                    })
            ),

            Action::make('approve')
                ->label('Approve')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Approve document')
                ->modalDescription(fn (): string => ($this->record?->currentUserHasPendingApproval() || $this->record?->hasDocumentApprovers())
                    ? 'Confirm your approval for "'.$this->record->name.'"? Other pending approvals/signatures may still be required.'
                    : 'Approve and lock "'.$this->record->name.'"?')
                ->modalSubmitActionLabel('Approve')
                ->visible(fn (): bool => ! ($this->record?->trashed() ?? true)
                    && ($this->record?->currentUserCanApprove() ?? false))
                ->action(function (): void {
                    $record = $this->record;
                    if (! $record instanceof Document) {
                        return;
                    }

                    $previous = $record->registryStatus();
                    if ($record->paymentReport !== null) {
                        DocumentResource::confirmPaymentReportDocument($record);
                    } elseif ($record->dividendPaymentReport !== null) {
                        DocumentResource::confirmDividendPaymentReportDocument($record);
                    } elseif ($record->currentUserHasPendingApproval() || $record->hasDocumentApprovers()) {
                        DocumentResource::confirmOrJoinDocumentApproval($record);
                    } else {
                        DocumentResource::approveDocument($record);
                    }
                    $this->record->refresh();
                    $this->fillForm();

                    if ($this->record instanceof Document && DocumentResource::shouldAskApprovingPersons($previous, $this->record)) {
                        $this->openApprovingPersonsPopup($this->record);
                    }
                }),

            Action::make('sign')
                ->label('Sign')
                ->icon('heroicon-o-finger-print')
                ->color('info')
                ->requiresConfirmation()
                ->modalHeading('Sign document')
                ->modalDescription(fn (): string => ($this->record?->awaitsDokobitSignature() ?? false)
                    ? 'Open Dokobit to complete your digital signature for "'.$this->record->name.'".'
                    : 'Start Dokobit digital signing for "'.$this->record->name.'"? You will be the signer.')
                ->modalSubmitActionLabel('Sign')
                ->visible(fn (): bool => ! ($this->record?->trashed() ?? true)
                    && ($this->record?->currentUserCanSign() ?? false))
                ->action(function () {
                    $result = DocumentResource::signDocument($this->record, $this);
                    $this->record->refresh();
                    $this->fillForm();

                    return $result;
                }),

            DocumentSignAction::make()
                ->record($this->getRecord())
                ->visible(fn (): bool => ! ($this->record?->trashed() ?? true)),

            $this->previewGeneratedPdfAction(),

            DeleteAction::make()
                ->modalHeading('Delete document')
                ->modalDescription(function (): string {
                    $record = $this->getRecord();
                    $name = $record instanceof Document ? $record->name : 'this document';

                    return 'Move "'.$name.'" to Deleted? The file stays, and the document can be restored.';
                })
                ->modalSubmitActionLabel('Delete')
                ->successNotificationTitle('Document moved to Deleted')
                ->visible(function (): bool {
                    $record = $this->getRecord();

                    return $record instanceof Document && ! $record->trashed();
                }),

            ForceDeleteAction::make()
                ->modalHeading('Permanently delete document')
                ->modalDescription(function (): string {
                    $record = $this->getRecord();
                    $name = $record instanceof Document ? $record->name : 'this document';

                    return 'This will permanently delete "'.$name.'" and remove its file(s) from SharePoint. This cannot be undone.';
                })
                ->modalSubmitActionLabel('Delete permanently')
                ->successNotificationTitle('Document deleted')
                ->visible(function (): bool {
                    $record = $this->getRecord();

                    return $record instanceof Document
                        && $record->trashed()
                        && DocumentResource::userCanForceDeleteDocuments();
                }),

            RestoreAction::make()
                ->visible(fn (): bool => $this->record?->trashed() ?? false),
        ];
    }

    protected function makeHeaderSaveAction(): Action
    {
        return parent::makeHeaderSaveAction()
            ->visible(fn (): bool => ! ($this->record?->isLocked() ?? false)
                && ! ($this->record?->trashed() ?? false));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>|null
     */
    private static function approvingPersonIdsFromForm(array $data): ?array
    {
        if (! array_key_exists('approving_person_ids', $data)) {
            return null;
        }

        $ids = $data['approving_person_ids'];
        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $ids),
            static fn (int $id): bool => $id > 0,
        ));
    }
}
