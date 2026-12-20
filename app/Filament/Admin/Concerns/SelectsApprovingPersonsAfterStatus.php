<?php

namespace App\Filament\Admin\Concerns;

use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Models\Document;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;

trait SelectsApprovingPersonsAfterStatus
{
    public ?int $pendingApprovingPersonsDocumentId = null;

    public function selectApprovingPersonsAction(): Action
    {
        return Action::make('selectApprovingPersons')
            ->modalHeading('Approving persons')
            ->modalDescription('Select the people whose signatures are on this document.')
            ->modalSubmitActionLabel('Save')
            ->modalCancelAction(false)
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            ->fillForm(function (Action $action): array {
                $document = $this->approvingPersonsDocument($action->getArguments());

                return [
                    'approving_person_ids' => $document?->resolvedApprovingPersonIds() ?? [],
                ];
            })
            ->form([
                Select::make('approving_person_ids')
                    ->label('Approving persons')
                    ->options(function (): array {
                        $document = $this->pendingApprovingPersonsDocument();

                        return DocumentResource::approvingPersonOptions($document);
                    })
                    ->getOptionLabelsUsing(fn (array $values): array => DocumentResource::approvingPersonLabels($values))
                    ->multiple()
                    ->searchable()
                    ->preload()
                    ->native(false)
                    ->required()
                    ->minItems(1),
            ])
            ->action(function (array $data, array $arguments): void {
                $document = $this->approvingPersonsDocument($arguments);
                $pendingId = $this->pendingApprovingPersonsDocumentId;

                if (
                    ! $document instanceof Document
                    || $pendingId === null
                    || (int) $document->getKey() !== $pendingId
                    || ! DocumentResource::canEdit($document)
                    || ! $document->registryStatus()->asksForApprovingPersons()
                ) {
                    Notification::make()
                        ->title('Document not found')
                        ->danger()
                        ->send();

                    return;
                }

                $ids = $data['approving_person_ids'] ?? [];
                $ids = is_array($ids) ? $ids : [];

                if ($ids === []) {
                    Notification::make()
                        ->title('Select at least one person')
                        ->danger()
                        ->send();

                    return;
                }

                $document->recordApprovingPersons($ids);
                $this->pendingApprovingPersonsDocumentId = null;

                if (method_exists($this, 'resetTable')) {
                    $this->resetTable();
                }

                if (method_exists($this, 'fillForm') && isset($this->record)) {
                    $this->record = $document->fresh() ?? $document;
                    $this->fillForm();
                }

                Notification::make()
                    ->title('Approving persons saved')
                    ->success()
                    ->send();
            });
    }

    public function openApprovingPersonsPopup(Document $document): void
    {
        if (! DocumentResource::canEdit($document) || ! $document->registryStatus()->asksForApprovingPersons()) {
            return;
        }

        $this->pendingApprovingPersonsDocumentId = (int) $document->getKey();

        $this->mountAction('selectApprovingPersons', [
            'documentId' => $document->getKey(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function approvingPersonsDocument(array $arguments): ?Document
    {
        $id = $arguments['documentId'] ?? $this->pendingApprovingPersonsDocumentId;

        if (! is_numeric($id)) {
            return null;
        }

        $document = Document::query()->find((int) $id);

        return $document instanceof Document ? $document : null;
    }

    private function pendingApprovingPersonsDocument(): ?Document
    {
        if ($this->pendingApprovingPersonsDocumentId === null) {
            return null;
        }

        $document = Document::query()->find($this->pendingApprovingPersonsDocumentId);

        return $document instanceof Document ? $document : null;
    }
}
