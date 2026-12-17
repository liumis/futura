<?php

namespace App\Filament\Admin\Resources\DocumentTypes\Pages;

use App\Filament\Admin\Resources\DocumentTypes\DocumentTypeResource;
use App\Filament\Admin\Resources\Pages\EditRecord;
use App\Models\DocumentType;

class EditDocumentType extends EditRecord
{
    protected static string $resource = DocumentTypeResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();
        assert($record instanceof DocumentType);

        return DocumentTypeResource::mutateWorkflowFormDataBeforeFill($data, $record);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return DocumentTypeResource::mutateWorkflowFormDataBeforeSave($data);
    }
}
