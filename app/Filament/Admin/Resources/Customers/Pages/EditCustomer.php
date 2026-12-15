<?php

namespace App\Filament\Admin\Resources\Customers\Pages;

use App\Filament\Admin\Concerns\SavesCustomerCollectionVisibility;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Pages\EditRecord;
use App\Models\User;
use App\Services\SharepointCollectionCatalog;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Role;

class EditCustomer extends EditRecord
{
    use SavesCustomerCollectionVisibility;

    protected static string $resource = CustomerResource::class;

    /**
     * @return array<Action | ActionGroup>
     */
    protected function buildHeaderActions(): array
    {
        return [
            Action::make('inviteToSharepoint')
                ->label('Send SharePoint invitation')
                ->icon('heroicon-o-envelope')
                ->requiresConfirmation()
                ->modalHeading('Send a SharePoint invitation?')
                ->modalDescription('The customer receives an email invitation to the product documents catalog. Files on the customer site stay as portal downloads.')
                ->modalSubmitActionLabel('Send invitation')
                ->action(function (): void {
                    $customer = $this->getRecord();
                    if (! $customer instanceof User) {
                        return;
                    }

                    if (SharepointCollectionCatalog::invite($customer, force: true)) {
                        Notification::make()
                            ->title('SharePoint invitation sent')
                            ->body('Sent to '.$customer->email)
                            ->success()
                            ->send();
                    }
                }),
            ...parent::buildHeaderActions(),
        ];
    }

    /**
     * @var list<int>|null
     */
    protected ?array $pendingRoleIds = null;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        unset($data['password']);

        $record = $this->getRecord();
        if ($record instanceof User) {
            $data['visible_collection_ids'] = $this->visibleCollectionIdsForForm($record);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $formState = is_array($this->data ?? null) ? $this->data : [];

        if (array_key_exists('name', $formState)) {
            $data['name'] = $formState['name'];
        }

        if (array_key_exists('surname', $formState)) {
            $data['surname'] = $formState['surname'];
        }

        if (! filled($data['password'] ?? null)) {
            unset($data['password']);
        }

        $customerRoleId = Role::query()
            ->where('name', User::ROLE_CUSTOMER)
            ->where('guard_name', 'web')
            ->value('id');

        $rolesState = $customerRoleId ? [(int) $customerRoleId] : [];

        $actor = auth()->user();
        if ($actor instanceof User) {
            $rolesState = $actor->filterAssignableRoleIds($rolesState);
        }

        $this->pendingRoleIds = $rolesState;
        unset($data['roles'], $data['modules'], $data['homepage_module'], $data['notification_overrides'], $data['notification_types']);

        $data['modules'] = null;
        $data['homepage_module'] = null;

        return $this->pullVisibleCollectionIds($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $record */
        $record->fill($data);
        $record->save();

        return $record->refresh();
    }

    protected function afterSave(): void
    {
        if ($this->pendingRoleIds === null || ! $this->record instanceof User) {
            return;
        }

        $this->record->roles()->sync($this->pendingRoleIds);
        $this->saveVisibleCollections();
    }
}
