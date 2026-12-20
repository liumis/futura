<?php

namespace App\Filament\Admin\Concerns;

use App\Filament\Admin\Resources\Documents\DocumentResource;
use App\Models\Document;
use Filament\Actions\Action;
use Illuminate\Contracts\View\View;

trait ShowsRelatedDocuments
{
    public function relatedDocumentsAction(): Action
    {
        return Action::make('relatedDocuments')
            ->modalHeading('Related documents')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->modalContent(function (Action $action): View {
                $document = $this->relatedDocumentsRecord($action->getArguments());

                return view('filament.admin.resources.documents.related-documents-modal', [
                    'documents' => $document?->linkedDocuments() ?? collect(),
                ]);
            });
    }

    public function openRelatedDocuments(int $documentId): void
    {
        $document = Document::query()->find($documentId);

        if (! $document instanceof Document || ! DocumentResource::canViewAny()) {
            return;
        }

        $this->mountAction('relatedDocuments', [
            'documentId' => $document->getKey(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function relatedDocumentsRecord(array $arguments): ?Document
    {
        $id = $arguments['documentId'] ?? null;

        if (! is_numeric($id)) {
            return null;
        }

        $document = Document::query()->find((int) $id);

        return $document instanceof Document ? $document : null;
    }
}
