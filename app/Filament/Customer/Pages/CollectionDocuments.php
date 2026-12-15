<?php

namespace App\Filament\Customer\Pages;

use App\Models\Collection;
use App\Models\User;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

class CollectionDocuments extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Product documents';

    protected static ?string $title = 'Product documents';

    protected static string|UnitEnum|null $navigationGroup = 'Documents';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'product-documents';

    protected string $view = 'filament.customer.pages.collection-documents';

    public static function canAccess(): bool
    {
        return auth()->user()?->hasRole(User::ROLE_CUSTOMER) ?? false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        $user = auth()->user();

        return $user instanceof User
            && $user->hasRole(User::ROLE_CUSTOMER)
            && static::groupsFor($user) !== [];
    }

    /**
     * @return list<array{name: string, files: list<array{name: string, url: string}>}>
     */
    public function documentGroups(): array
    {
        $user = auth()->user();

        return $user instanceof User ? static::groupsFor($user) : [];
    }

    /**
     * @return list<array{name: string, files: list<array{name: string, url: string}>}>
     */
    public static function groupsFor(User $user): array
    {
        return Collection::query()
            ->orderBy('name')
            ->visibleTo($user)
            ->get()
            ->map(fn (Collection $collection): array => [
                'name' => (string) $collection->name,
                'files' => $collection->customerFileLinks(),
            ])
            ->filter(fn (array $group): bool => $group['files'] !== [])
            ->values()
            ->all();
    }
}
