<?php

namespace App\Filament\Admin\Resources\Customers\Pages;

use App\Filament\Admin\Concerns\SavesCustomerCollectionVisibility;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Models\Invoice;
use App\Models\User;
use Filament\Resources\Pages\CreateRecord;
use Spatie\Permission\Models\Role;

class CreateCustomer extends CreateRecord
{
    use SavesCustomerCollectionVisibility;

    protected static string $resource = CustomerResource::class;

    /**
     * @var list<int>|null
     */
    protected ?array $pendingRoleIds = null;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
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

        if (($data['payment_term'] ?? null) === null || $data['payment_term'] === '') {
            $data['payment_term'] = Invoice::DEFAULT_PAYMENT_TERM_DAYS;
        }

        return $this->pullVisibleCollectionIds($data);
    }

    protected function afterCreate(): void
    {
        if ($this->pendingRoleIds === null || ! $this->record instanceof User) {
            return;
        }

        $this->record->roles()->sync($this->pendingRoleIds);
        $this->saveVisibleCollections();
    }
}
