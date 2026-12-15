<?php

namespace App\Filament\Admin\Concerns;

use App\Models\Collection;
use App\Models\User;
use App\Services\SharepointCollectionCatalog;

trait SavesCustomerCollectionVisibility
{
    /**
     * @var list<int|string>|null
     */
    protected ?array $pendingVisibleCollectionIds = null;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function pullVisibleCollectionIds(array $data): array
    {
        $formState = is_array($this->data ?? null) ? $this->data : [];

        if (array_key_exists('visible_collection_ids', $data) || array_key_exists('visible_collection_ids', $formState)) {
            $ids = $formState['visible_collection_ids'] ?? $data['visible_collection_ids'] ?? [];
            $this->pendingVisibleCollectionIds = is_array($ids) ? array_values($ids) : [];
        }

        unset($data['visible_collection_ids']);

        return $data;
    }

    /**
     * @return list<int>
     */
    protected function visibleCollectionIdsForForm(?User $user): array
    {
        if ($user instanceof User && $user->restrict_collections) {
            return $user->visibleCollections()
                ->pluck('collections.id')
                ->map(fn (mixed $id): int => (int) $id)
                ->all();
        }

        return Collection::query()
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    protected function saveVisibleCollections(bool $inviteToCatalog = false): void
    {
        if ($this->pendingVisibleCollectionIds === null || ! $this->record instanceof User) {
            return;
        }

        if (! $this->record->hasRole(User::ROLE_CUSTOMER)) {
            return;
        }

        $this->record->syncVisibleCollections($this->pendingVisibleCollectionIds);

        if ($inviteToCatalog) {
            SharepointCollectionCatalog::invite($this->record);
        }
    }
}
