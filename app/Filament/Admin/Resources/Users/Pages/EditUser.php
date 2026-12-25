<?php

namespace App\Filament\Admin\Resources\Users\Pages;

use App\Filament\Admin\Concerns\SavesCustomerCollectionVisibility;
use App\Filament\Admin\Resources\Pages\EditRecord;
use App\Filament\Admin\Resources\Users\UserResource;
use App\Filament\Admin\Support\ExportUserLoginSnapshotAction;
use App\Models\Invoice;
use App\Models\User;
use App\Services\AdminHomepage;
use App\Services\InAppNotificationPreferences;
use Illuminate\Database\Eloquent\Model;

class EditUser extends EditRecord
{
    use SavesCustomerCollectionVisibility;

    protected static string $resource = UserResource::class;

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

        $overrides = is_array($data['notification_overrides'] ?? null)
            ? $data['notification_overrides']
            : null;

        return array_merge($data, InAppNotificationPreferences::formStateFromOverrides($overrides));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Livewire form state (statePath: data) — keep name fields even if dehydrate skips them.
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

        $record = $this->getRecord();
        if ($record instanceof User
            && $record->isLastAdmin()
            && $record->isActive()
            && array_key_exists('is_active', $data)
            && ! (bool) $data['is_active']
        ) {
            $data['is_active'] = true;
        }

        $rolesState = $formState['roles'] ?? ($data['roles'] ?? []);
        $rolesState = is_array($rolesState) ? $rolesState : [];

        $actor = auth()->user();
        if ($actor instanceof User) {
            $rolesState = $actor->filterAssignableRoleIds($rolesState);
        }

        $this->pendingRoleIds = $rolesState;
        $this->data['roles'] = $rolesState;
        unset($data['roles']);

        if (User::formStateIncludesProjectManagerRole($rolesState)) {
            $data['modules'] = User::normalizeAssignableModules(
                is_array($formState['modules'] ?? null)
                    ? $formState['modules']
                    : (is_array($data['modules'] ?? null) ? $data['modules'] : null)
            );
        } else {
            $data['modules'] = null;
        }

        if (! User::formStateIncludesCustomerRole($rolesState)) {
            $data['customer_level_id'] = null;
            foreach ([
                'company_name',
                'company_country',
                'company_address',
                'company_shipping_address',
                'company_code',
                'company_vat',
                'payment_term',
            ] as $field) {
                $data[$field] = null;
            }

            $data['homepage_module'] = AdminHomepage::normalize(
                isset($formState['homepage_module'])
                    ? (string) $formState['homepage_module']
                    : (isset($data['homepage_module']) ? (string) $data['homepage_module'] : null)
            );

            $extracted = InAppNotificationPreferences::extractOverridesFromFormData(
                array_merge($data, $formState)
            );
            $data = $extracted['data'];
            $data['notification_overrides'] = $extracted['overrides'];
        } else {
            $data['homepage_module'] = null;
            $data['notification_overrides'] = null;
            foreach (array_keys(InAppNotificationPreferences::formStateFromOverrides(null)) as $key) {
                unset($data[$key]);
            }

            if (array_key_exists('payment_term', $data)
                && ($data['payment_term'] === null || $data['payment_term'] === '')
            ) {
                $data['payment_term'] = Invoice::DEFAULT_PAYMENT_TERM_DAYS;
            }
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
