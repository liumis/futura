<?php

namespace App\Filament\Admin\Resources\DocumentTemplates\Pages;

use App\Filament\Admin\Resources\DocumentTemplates\DocumentTemplateResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditDocumentTemplate extends EditRecord
{
    protected static string $resource = DocumentTemplateResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Keep key / name / category immutable from the form.
        unset($data['key'], $data['name'], $data['category'], $data['description']);

        $existing = $this->record instanceof \App\Models\DocumentTemplate
            ? $this->record->fieldMap()
            : [];

        $incoming = is_array($data['fields'] ?? null) ? $data['fields'] : [];
        $merged = $existing;

        foreach ($incoming as $name => $value) {
            if (! is_string($name)) {
                continue;
            }

            $merged[$name] = is_scalar($value) ? (string) $value : '';
        }

        $data['fields'] = $merged;

        return $data;
    }

    protected function getSavedNotification(): ?Notification
    {
        return Notification::make()
            ->success()
            ->title('Template saved')
            ->body('New leave documents will use this wording. Regenerate existing PDFs if needed.');
    }
}
