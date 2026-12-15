<?php

namespace App\Filament\Admin\Concerns;

use App\Models\Collection;
use App\Models\SharepointSetting;
use App\Services\DocumentBinaryStore;
use App\Services\SharepointCollectionUploader;
use Filament\Notifications\Notification;
use Throwable;

trait UploadsCollectionToSharepoint
{
    /**
     * @param  list<string>  $localPaths
     */
    protected function uploadCollectionFilesToSharepoint(?Collection $collection, array $localPaths): void
    {
        $localPaths = array_values(array_filter($localPaths, fn ($path): bool => filled($path)));

        if ($collection === null || $localPaths === []) {
            return;
        }

        if (! SharepointSetting::instance()->isReady()) {
            DocumentBinaryStore::deleteLocalPaths($localPaths);

            Notification::make()
                ->title('SharePoint required')
                ->body('Collection documents are stored only on SharePoint. Enable and configure System → Integrations → SharePoint, then upload again.')
                ->danger()
                ->send();

            return;
        }

        try {
            $files = SharepointCollectionUploader::ingestLocalUploads($collection->fresh() ?? $collection, $localPaths);
            $paths = array_column($files, 'path');

            Notification::make()
                ->title(count($localPaths) === 1 ? 'Stored on SharePoint' : 'Stored '.count($localPaths).' files on SharePoint')
                ->body(implode("\n", $paths))
                ->success()
                ->send();
        } catch (Throwable $exception) {
            Notification::make()
                ->title('SharePoint upload failed')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * @return list<string>
     */
    protected function normalizeUploadedFilePaths(mixed $state): array
    {
        if (blank($state)) {
            return [];
        }

        if (is_array($state)) {
            return array_values(array_filter($state, fn ($path): bool => filled($path) && is_string($path)));
        }

        return is_string($state) ? [$state] : [];
    }
}
