<?php

namespace App\Filament\Admin\Resources\Collections\Pages;

use App\Filament\Admin\Concerns\UploadsCollectionToSharepoint;
use App\Filament\Admin\Resources\Collections\CollectionResource;
use App\Filament\Admin\Resources\Pages\EditRecord;
use App\Models\Collection;
use App\Models\User;
use App\Services\SharepointCollectionCatalog;
use Filament\Actions;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;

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
            Actions\Action::make('inviteCustomer')
                ->label('Invite customer')
                ->icon('heroicon-o-envelope')
                ->form([
                    Select::make('user_id')
                        ->label('Customer')
                        ->options(fn (): array => User::query()
                            ->role(User::ROLE_CUSTOMER)
                            ->orderBy('company_name')
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (User $user): array => [
                                (int) $user->getKey() => $user->displayName(),
                            ])
                            ->all())
                        ->searchable()
                        ->required()
                        ->native(false),
                ])
                ->modalHeading(fn (): string => 'Invite a customer to '.($this->record instanceof Collection ? $this->record->name : 'this collection'))
                ->modalDescription('Sends a SharePoint email invitation to this collection folder. The customer portal still downloads files without opening SharePoint.')
                ->modalSubmitActionLabel('Send invitation')
                ->action(function (array $data): void {
                    $record = $this->getRecord();
                    $customer = User::query()->find($data['user_id'] ?? null);
                    if (! $record instanceof Collection || ! $customer instanceof User) {
                        return;
                    }

                    if (SharepointCollectionCatalog::inviteToCollection($customer, $record)) {
                        Notification::make()
                            ->title('SharePoint invitation sent')
                            ->body('Sent to '.$customer->email.' for '.$record->name)
                            ->success()
                            ->send();
                    }
                }),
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
