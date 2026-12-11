<?php

namespace App\Filament\Admin\Resources\Shareholders\Pages;

use App\Filament\Admin\Resources\Pages\EditRecord;
use App\Filament\Admin\Resources\Shareholders\ShareholderResource;
use App\Models\Shareholder;
use App\Services\ShareholderCertificateDocumentService;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class EditShareholder extends EditRecord
{
    protected static string $resource = ShareholderResource::class;

    protected ?string $pendingCertificatePath = null;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $this->pendingCertificatePath = $this->resolveCertificateUploadPath();
        unset($data['certificate_upload']);

        return $data;
    }

    protected function afterSave(): void
    {
        /** @var Shareholder $shareholder */
        $shareholder = $this->record;

        if ((float) $shareholder->shareholder_percentage >= 100) {
            $shareholder->makeSoleShareholder(deleteOthers: true);
        }

        $path = $this->pendingCertificatePath;
        $this->pendingCertificatePath = null;

        if ($path === null || $path === '') {
            return;
        }

        $absolute = Storage::disk('local')->path($path);
        if (! is_file($absolute)) {
            Notification::make()
                ->title('Certificate upload missing on disk')
                ->warning()
                ->send();

            return;
        }

        try {
            ShareholderCertificateDocumentService::attachFromLocalPath(
                $shareholder->fresh(),
                $absolute,
                auth()->user(),
            );

            Notification::make()
                ->title('Share certificate attached')
                ->success()
                ->send();
        } catch (\Throwable $exception) {
            Notification::make()
                ->title('Could not attach certificate')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    protected function resolveCertificateUploadPath(): ?string
    {
        $upload = data_get($this->data, 'certificate_upload');

        if ($upload === null && method_exists($this->form, 'getRawState')) {
            $upload = $this->form->getRawState()['certificate_upload'] ?? null;
        }

        $path = is_array($upload) ? ($upload[0] ?? null) : $upload;

        return is_string($path) && $path !== '' ? $path : null;
    }
}
