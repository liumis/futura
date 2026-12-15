<?php

namespace App\Filament\Admin\Resources\Collections\Pages;

use App\Filament\Admin\Concerns\UploadsCollectionToSharepoint;
use App\Filament\Admin\Resources\Collections\CollectionResource;
use App\Filament\Admin\Resources\Pages\EditRecord;
use App\Models\Collection;
use Filament\Actions;

class EditCollection extends EditRecord
{
    use UploadsCollectionToSharepoint;

    protected static string $resource = CollectionResource::class;

    /**
     * @var list<string>
     */
    protected array $pendingLocalUploads = [];

    protected function buildHeaderActions(): array
    {
        return [
            Actions\Action::make('addNew')
                ->label('Add new')
                ->icon('heroicon-o-plus')
                ->url(fn (): string => static::getResource()::getUrl('create'))
                ->color('primary'),
            Actions\DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['documents'] = [];

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->pendingLocalUploads = $this->normalizeUploadedFilePaths($data['documents'] ?? null);
        unset($data['documents']);

        return $data;
    }

    protected function afterSave(): void
    {
        $record = $this->record instanceof Collection ? $this->record : null;
        $this->uploadCollectionFilesToSharepoint($record, $this->pendingLocalUploads);
        $this->pendingLocalUploads = [];

        $this->record?->refresh();
        $this->fillForm();
    }
}
