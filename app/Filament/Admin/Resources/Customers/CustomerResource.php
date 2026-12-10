<?php

namespace App\Filament\Admin\Resources\Customers;

use App\Filament\Admin\Resources\Users\UserResource;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class CustomerResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $slug = 'customers';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationLabel = 'Customers';

    protected static ?string $modelLabel = 'Customer';

    protected static ?string $pluralModelLabel = 'Customers';

    protected static string|UnitEnum|null $navigationGroup = 'Products and orders';

    protected static ?int $navigationSort = 0;

    public static function form(Schema $schema): Schema
    {
        return UserResource::form($schema, customersOnly: true);
    }

    public static function table(Table $table): Table
    {
        return UserResource::table($table, customersOnly: true);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['customerLevel', 'vatRate', 'roles'])
            ->withCount('orders')
            ->withMax('orders', 'order_date')
            ->whereHas(
                'roles',
                fn (Builder $query): Builder => $query->where('name', User::ROLE_CUSTOMER),
            );
    }

    public static function canViewAny(): bool
    {
        return auth()->user()?->canManageUsers() ?? false;
    }

    public static function canCreate(): bool
    {
        return auth()->user()?->canManageUsers() ?? false;
    }

    public static function canEdit($record): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && $record instanceof User && $record->hasRole(User::ROLE_CUSTOMER)
            ? $actor->canEditUser($record)
            : false;
    }

    public static function canDelete($record): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && $record instanceof User && $record->hasRole(User::ROLE_CUSTOMER)
            ? $actor->canDeleteUser($record)
            : false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCustomers::route('/'),
            'create' => Pages\CreateCustomer::route('/create'),
            'edit' => Pages\EditCustomer::route('/{record}/edit'),
        ];
    }
}
