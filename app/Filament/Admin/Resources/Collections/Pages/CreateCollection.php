<?php

namespace App\Filament\Admin\Resources\Collections\Pages;

use App\Filament\Admin\Concerns\UploadsCollectionToSharepoint;
use App\Filament\Admin\Resources\Collections\CollectionResource;
use App\Models\Collection;
use Filament\Resources\Pages\CreateRecord;

class CreateCollection extends CreateRecord
{
    use UploadsCollectionToSharepoint;

    protected static string $resource = CollectionResource::class;

    /**
     * @var list<string>
     */
    protected array $pendingLocalUploads = [];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->pendingLocalUploads = $this->normalizeUploadedFilePaths($data['documents'] ?? null);
        unset($data['documents']);

        return $data;
    }

    protected function afterCreate(): void
    {
        $record = $this->record instanceof Collection ? $this->record : null;
        $this->uploadCollectionFilesToSharepoint($record, $this->pendingLocalUploads);
        $this->pendingLocalUploads = [];
    }
}
