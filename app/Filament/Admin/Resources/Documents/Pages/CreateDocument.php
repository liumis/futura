<?php

namespace App\Filament\Admin\Resources\Documents\Pages;

use App\Enums\DocumentSignatureMark;
use App\Enums\DocumentStatus;
use App\Filament\Admin\Concerns\CreatesBrandedDocumentPdf;
use App\Filament\Admin\Concerns\SelectsApprovingPersonsAfterStatus;
use App\Filament\Admin\Concerns\HasDokobitSigningModal;
use App\Filament\Admin\Concerns\UploadsDocumentToSharepoint;
use App\Filament\Admin\Resources\Documents\DocumentApprovalForm;
use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Models\Document;
use App\Services\DocumentConfirmationService;
use App\Services\DocumentTypeRequiredPeopleApplier;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use RuntimeException;

class CreateDocument extends CreateRecord
{
    use CreatesBrandedDocumentPdf;
    use SelectsApprovingPersonsAfterStatus;
    use HasDokobitSigningModal;
    use UploadsDocumentToSharepoint;

    protected static string $resource = DocumentResource::class;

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

    protected bool $shouldApproveAfterCreate = false;

    protected bool $shouldMarkAsSigned = false;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->captureDocumentBodyPdf();
        $this->pendingLocalUploads = array_values(array_unique([
            ...$this->normalizeUploadedFilePaths($data['file_path'] ?? null),
            ...$this->generatedPdfPaths,
        ]));
        unset($data['file_path']);

        $this->pendingWorkflow = DocumentApprovalForm::extractFromFormData($data);

        try {
            DocumentApprovalForm::assertCanStartWithFiles(
                $this->pendingWorkflow,
                $this->pendingLocalUploads,
                null,
                $this->shouldApproveAfterCreate,
                $this->shouldMarkAsSigned,
            );
        } catch (RuntimeException $exception) {
            $this->shouldApproveAfterCreate = false;
            $this->shouldMarkAsSigned = false;

            Notification::make()
                ->title('Cannot save')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            $this->halt();
        }

        $data['user_uploaded_id'] = auth()->id();
        $data['flag_approved'] = false;
        $data['status'] = filled($data['status'] ?? null) ? $data['status'] : 'new';
        $data['status_changed_at'] = filled($data['status_changed_at'] ?? null) ? $data['status_changed_at'] : now();

        $mark = DocumentSignatureMark::tryFrom((string) ($data['signature_mark'] ?? ''));
        if (! $mark instanceof DocumentSignatureMark || $mark === DocumentSignatureMark::Awaiting) {
            unset($data['signature_mark']);
        } else {
            $data['signature_mark'] = $mark->value;
        }

        if (! DocumentResource::userCanEditDocumentDates()) {
            $data['document_date'] = now()->toDateString();
            $data['uploaded_on'] = now()->toDateString();
        } elseif (blank($data['uploaded_on'] ?? null)) {
            $data['uploaded_on'] = now()->toDateString();
        }

        return $data;
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()
            ->label('Save');
    }

    protected function getCreateAndApproveFormAction(): Action
    {
        return Action::make('createAndApprove')
            ->label('Save and approve')
            ->color('success')
            ->icon('heroicon-o-check-badge')
            ->requiresConfirmation()
            ->modalHeading('Save and approve')
            ->modalDescription('Save this document and approve it now? The document will be locked after approval. Do not select other approvers/signers for this action.')
            ->modalSubmitActionLabel('Save and approve')
            ->action('createAndApprove');
    }

    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()
            ->label('Save & create another');
    }

    protected function getFormActions(): array
    {
        return [
            $this->getCreateFormAction(),
            $this->getCreateAndApproveFormAction(),
            ...($this->canCreateAnother() ? [$this->getCreateAnotherFormAction()] : []),
            $this->getCancelFormAction(),
        ];
    }

    public function createAndApprove(): void
    {
        $this->shouldApproveAfterCreate = true;

        $this->create();
    }

    protected function afterCreate(): void
    {
        if ($this->record) {
            $this->uploadDocumentFilesToSharepoint($this->record, $this->pendingLocalUploads);
            app(DocumentConfirmationService::class)
                ->enrollDocument($this->record->fresh(['documentType', 'confirmationUsers']));
        }

        $this->pendingLocalUploads = [];
        $this->generatedPdfPaths = [];

        if ($this->shouldMarkAsSigned && $this->record) {
            $this->shouldMarkAsSigned = false;
            $this->shouldApproveAfterCreate = false;
            $this->record = DocumentApprovalForm::markUploadedAsSignedAfterSave($this->record);
            $this->pendingWorkflow = [
                DocumentApprovalForm::APPROVER_IDS => [],
                DocumentApprovalForm::SIGNER_IDS => [],
                DocumentApprovalForm::EXTERNAL_INVITEES => [],
            ];
            $this->applyCreatedRegistryStatus();
            $this->rememberApprovingPersonsPopup();

            return;
        }

        if ($this->record && DocumentApprovalForm::hasSelection($this->pendingWorkflow)) {
            $result = DocumentApprovalForm::startAfterSave(
                $this->record,
                $this->pendingWorkflow,
                $this,
            );

            if ($result !== null) {
                $this->record = $result['document'];
            }

            $this->shouldApproveAfterCreate = false;
            $this->pendingWorkflow = [
                DocumentApprovalForm::APPROVER_IDS => [],
                DocumentApprovalForm::SIGNER_IDS => [],
                DocumentApprovalForm::EXTERNAL_INVITEES => [],
            ];
            $this->applyCreatedRegistryStatus();
            $this->rememberApprovingPersonsPopup();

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

        if ($this->shouldApproveAfterCreate && $this->record) {
            $this->shouldApproveAfterCreate = false;

            if (DocumentResource::approveDocument($this->record->fresh(), notify: false)) {
                $this->record->refresh();
            }
        }

        $this->applyCreatedRegistryStatus();

        $this->pendingWorkflow = [
            DocumentApprovalForm::APPROVER_IDS => [],
            DocumentApprovalForm::SIGNER_IDS => [],
            DocumentApprovalForm::EXTERNAL_INVITEES => [],
        ];

        $this->rememberApprovingPersonsPopup();
    }

    private function rememberApprovingPersonsPopup(): void
    {
        if (! $this->record instanceof Document) {
            return;
        }

        $document = $this->record->fresh() ?? $this->record;
        $document = DocumentResource::alignRegistryStatusWithSignature($document);
        $this->record = $document;

        if ($document->registryStatus()->asksForApprovingPersons()) {
            session()->flash('select_approving_persons', $document->getKey());
        }
    }

    private function applyCreatedRegistryStatus(): void
    {
        if (! $this->record instanceof Document) {
            return;
        }

        $document = $this->record->fresh() ?? $this->record;
        $status = $document->registryStatus();

        if ($document->isApproved() && in_array($status, [DocumentStatus::New, DocumentStatus::Approved], true)) {
            $this->record = $document;

            return;
        }

        if ($status === DocumentStatus::New && ! $document->isApproved()) {
            return;
        }

        try {
            $this->record = DocumentResource::changeRegistryStatus(
                $document,
                $status,
                $document->status_changed_at,
                $document->approving_persons,
                $document->approvingPersonIds() !== [] ? $document->approvingPersonIds() : null,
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

    protected function getCreatedNotificationTitle(): ?string
    {
        if ($this->record?->hasCompletedSignature()) {
            return 'Document saved and marked as signed';
        }

        if ($this->record?->isApproved()) {
            return 'Document saved and approved';
        }

        return parent::getCreatedNotificationTitle();
    }
}
