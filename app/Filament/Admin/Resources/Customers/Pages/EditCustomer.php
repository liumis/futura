<?php

namespace App\Filament\Admin\Resources\Customers\Pages;

use App\Filament\Admin\Concerns\SavesCustomerCollectionVisibility;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Pages\EditRecord;
use App\Filament\Admin\Support\ExportUserLoginSnapshotAction;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Models\Role;

class EditCustomer extends EditRecord
{
    use SavesCustomerCollectionVisibility;

    protected static string $resource = CustomerResource::class;

    /**
     * @var list<int>|null
     */
    protected ?array $pendingRoleIds = null;

    protected function getHeaderActions(): array
    {
        return [
            ExportUserLoginSnapshotAction::make(fn (): mixed => $this->getRecord()),
            ...parent::getHeaderActions(),
        ];
    }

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

        if (array_key_exists('payment_term', $data)
            && ($data['payment_term'] === null || $data['payment_term'] === '')
        ) {
            $data['payment_term'] = Invoice::DEFAULT_PAYMENT_TERM_DAYS;
        }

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
